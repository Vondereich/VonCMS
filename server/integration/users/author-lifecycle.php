<?php

/** Real controllers and projections with disposable SQLite; no installed data. */
function actionAuthorLifecycleChecks(): void
{
  global $root;
  foreach (['Writer', 'Moderator', 'Admin'] as $role) {
    $displayName = $role === 'Admin' ? '' : 'Nama & Penulis';
    $expectedCredit = $displayName !== '' ? $displayName : 'qa_member';
    $directory = actionFixture('author-' . strtolower($role));
    $db = actionDatabase($directory);
    $db
      ->prepare('UPDATE users SET role=?, display_name=? WHERE id=2')
      ->execute([$role, $displayName]);
    $db->exec(
      'CREATE TABLE posts(id INTEGER PRIMARY KEY,title TEXT,slug TEXT,content TEXT,excerpt TEXT,status TEXT,image_url TEXT,keywords TEXT,category TEXT,meta_description TEXT,author TEXT,author_id INT,scheduled_at TEXT,published_at TEXT,created_at TEXT,updated_at TEXT)',
    );
    $db->exec(
      'CREATE TABLE pages(id INTEGER PRIMARY KEY,title TEXT,slug TEXT,content TEXT,excerpt TEXT,status TEXT,keywords TEXT,meta_description TEXT,author TEXT,author_id INT,published_at TEXT,created_at TEXT,updated_at TEXT)',
    );
    $db->exec('CREATE TABLE comment_likes(user_id INT,comment_id INT)');
    $db->exec('ALTER TABLE comments ADD COLUMN likes INT DEFAULT 0');
    foreach (['posts', 'pages'] as $table) {
      $db->exec(
        "INSERT INTO $table(id,title,slug,content,excerpt,status,author,author_id,created_at,updated_at,published_at) VALUES(42,'Credit QA','credit-qa','Stored content','Stored excerpt','published',NULL,2,'2026-01-01 01:00:00','2026-01-02 01:00:00','2026-01-01 01:00:00'),(43,'Draft QA','draft-qa','Draft content','','draft','Older legacy credit',2,'2026-01-01 01:00:00','2026-01-02 01:00:00',NULL),(44,'Other author','other-author','Untouched','','published','Other credit',9,'2026-01-01 01:00:00','2026-01-02 01:00:00','2026-01-01 01:00:00')",
      );
    }
    $before = [];
    foreach (['posts', 'pages'] as $table) {
      $before[$table] = $db->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }
    $downgrade = actionRun($directory, [
      [
        'endpoint' => 'save_user.php',
        'actor' => ['id' => '1', 'role' => 'Root'],
        'input' => [
          'id' => 2,
          'username' => 'qa_member',
          'email' => 'qa@example.invalid',
          'display_name' => $displayName,
          'role' => 'Member',
          'avatar' => '',
          'bio' => '',
        ],
      ],
    ])[0];
    actionCheck(
      $downgrade['status'] === 200 && !empty($downgrade['body']['success']),
      'Approved role downgrade failed: ' . $downgrade['output'],
    );
    actionCheck(
      $db->query('SELECT role FROM users WHERE id=2')->fetchColumn() === 'Member',
      'Downgrade did not persist',
    );
    foreach (['posts', 'pages'] as $table) {
      actionCheck(
        $db->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ===
          $before[$table],
        'Downgrade touched ' . $table,
      );
    }
    $profile = actionRun($directory, [
      ['endpoint' => 'get_public_profile.php', 'query' => ['username' => 'qa_member']],
    ])[0];
    actionCheck(
      $profile['status'] === 200 && $profile['body']['user']['username'] === 'qa_member',
      'Downgraded Member lost public profile',
    );
    $post = actionRun($directory, [['endpoint' => 'get_post.php', 'query' => ['id' => '42']]])[0];
    actionCheck(
      $post['status'] === 200 &&
        $post['body']['post']['author'] === $expectedCredit &&
        $post['body']['post']['author_data']['hasProfile'] === true,
      'Existing Member byline/profile changed: ' . $post['output'],
    );
    $db->exec(
      "CREATE TRIGGER reject_user_delete BEFORE DELETE ON users BEGIN SELECT RAISE(ABORT, 'Controlled delete failure'); END",
    );
    $failedDelete = actionRun($directory, [
      [
        'endpoint' => 'delete_user.php',
        'actor' => ['id' => '1', 'role' => 'Root'],
        'input' => ['id' => '02'],
      ],
    ])[0];
    actionCheck(
      $failedDelete['status'] === 500 &&
        (int) $db->query('SELECT COUNT(*) FROM users WHERE id=2')->fetchColumn() === 1,
      'Failed delete lost account',
    );
    foreach (['posts', 'pages'] as $table) {
      actionCheck(
        $db->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ===
          $before[$table],
        'Failed delete changed credit or content: ' . $table,
      );
    }
    $db->exec('DROP TRIGGER reject_user_delete');
    $deleted = actionRun($directory, [
      [
        'endpoint' => 'delete_user.php',
        'actor' => ['id' => '1', 'role' => 'Root'],
        'input' => ['id' => '02'],
      ],
    ])[0];
    actionCheck(
      $deleted['status'] === 200 && !empty($deleted['body']['success']),
      'Delete account failed: ' . $deleted['output'],
    );
    actionCheck(
      (int) $db->query('SELECT COUNT(*) FROM users WHERE id=2')->fetchColumn() === 0,
      'Deleted account remains',
    );
    foreach (['posts', 'pages'] as $table) {
      $expected = $before[$table];
      foreach ($expected as &$row) {
        if ((int) $row['author_id'] === 2) {
          $row['author_id'] = null;
          $row['author'] = $expectedCredit;
        }
      }
      unset($row);
      actionCheck(
        $db->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) === $expected,
        'Deletion lost content, status, slug or edit clock: ' . $table,
      );
    }
    $post = actionRun($directory, [
      [
        'endpoint' => 'get_post.php',
        'query' => ['id' => '42'],
        'actor' => ['id' => '8', 'role' => 'Member'],
      ],
    ])[0];
    actionCheck(
      $post['status'] === 200 &&
        $post['body']['post']['author'] === $expectedCredit &&
        $post['body']['post']['author_data']['hasProfile'] === false &&
        $post['body']['post']['author_data']['username'] === '' &&
        !array_key_exists('author_id', $post['body']['post']),
      'Deleted author public Post projection changed: ' . $post['output'],
    );
    $page = actionRun($directory, [
      [
        'endpoint' => 'get_pages.php',
        'query' => ['id' => '42'],
        'actor' => ['id' => '8', 'role' => 'Member'],
      ],
    ])[0];
    actionCheck(
      $page['status'] === 200 &&
        $page['body']['pages'][0]['author'] === $expectedCredit &&
        $page['body']['pages'][0]['author_data']['hasProfile'] === false,
      'Deleted author public Page projection changed: ' . $page['output'],
    );
    $profile = actionRun($directory, [
      ['endpoint' => 'get_public_profile.php', 'query' => ['username' => 'qa_member']],
    ])[0];
    actionCheck($profile['status'] === 404, 'Deleted profile must be missing, not reassigned');
    // Reusing a username must not reattach historical content via its NULL owner ID.
    $db->exec(
      "INSERT INTO users(id,username,email,password,display_name,role) VALUES(8,'qa_member','new@example.invalid','dummy','Different person','Member')",
    );
    $post = actionRun($directory, [['endpoint' => 'get_post.php', 'query' => ['id' => '42']]])[0];
    actionCheck(
      $post['body']['post']['author'] === $expectedCredit &&
        $post['body']['post']['author_data']['hasProfile'] === false,
      'New account inherited an old byline/profile link',
    );
    // Execute the actual profile-filter expression independently of the list controller transport.
    $source = file_get_contents($root . '/public/api/get_posts.php');
    preg_match(
      '/\$statusClause\s*\.=\s*\'( AND \(u\.username = :authorName[^\r\n]+)\';/',
      $source,
      $match,
    );
    actionCheck(isset($match[1]), 'Author filter expression not found');
    $db->exec(
      "INSERT INTO posts(id,title,slug,content,status,author_id) VALUES(45,'New account post','new-account-post','New content','published',8)",
    );
    $filter = $db->prepare(
      "SELECT p.id FROM posts p LEFT JOIN users u ON p.author_id=u.id WHERE p.status='published'" .
        $match[1],
    );
    $filter->execute([
      'authorName' => 'qa_member',
      'legacyAuthorName' => 'qa_member',
      'existingAuthorName' => 'qa_member',
    ]);
    actionCheck(
      array_map('intval', $filter->fetchAll(PDO::FETCH_COLUMN)) === [45],
      'Reused username profile inherited another account historical credit',
    );
    $db = null;
  }
}
