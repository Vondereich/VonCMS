<?php
/** Maintained by api-action-boundaries.php; only its random, disposable fixtures are used. */
function actionEditorRevisionChecks(): void
{
  foreach (['post', 'page'] as $type) {
    $table = $type === 'post' ? 'posts' : 'pages';
    $endpoint = 'save_' . $type . '.php';
    $directory = actionFixture('editor-revision-' . $type);
    $db = actionDatabase($directory);
    $db->exec(
      'CREATE TABLE posts(id INTEGER PRIMARY KEY,title TEXT,slug TEXT,content TEXT,excerpt TEXT,status TEXT,image_url TEXT,keywords TEXT,category TEXT,meta_description TEXT,author_id INTEGER,scheduled_at TEXT,published_at TEXT,created_at TEXT,updated_at TEXT,views INT DEFAULT 0)',
    );
    $db->exec(
      'CREATE TABLE pages(id INTEGER PRIMARY KEY,title TEXT,slug TEXT,content TEXT,excerpt TEXT,status TEXT,keywords TEXT,meta_description TEXT,author TEXT,author_id INTEGER,published_at TEXT,created_at TEXT,updated_at TEXT)',
    );
    $db->exec(
      'CREATE TABLE content_audit_logs(content_type TEXT,content_id INTEGER,action TEXT,actor_user_id INTEGER,actor_username TEXT,actor_role TEXT,summary TEXT,context_json TEXT)',
    );
    $base = [
      'endpoint' => $endpoint,
      'case' => 'editor-inputs',
      'publicationReady' => true,
      'fixedEditTime' => true,
    ];
    $input = [
      'title' => 'Original',
      'slug' => 'revision-' . $type,
      'content' => '<p>Original body</p>',
      'excerpt' => 'Original',
      'keywords' => 'QA',
      'status' => 'draft',
      'category' => 'Berita',
    ];
    $run = static fn(array $payload, array $options = []): array => actionRun($directory, [
      $options + $base + ['input' => $payload],
    ])[0];
    $created = $run($input);
    actionCheck(
      $created['status'] === 200 && !empty($created['body']['id']),
      'Revision create failed: ' . $created['output'],
    );
    $id = (int) $created['body']['id'];
    $read = static fn(): array => $db
      ->query('SELECT * FROM ' . $table . ' WHERE id=' . $id)
      ->fetch(PDO::FETCH_ASSOC);
    $row = $read();
    $firstRevision = ContentRevision::forRow($type, $row);
    actionCheck(
      ($created['body']['contentRevision'] ?? '') === $firstRevision,
      'Create acknowledgement must identify the persisted row',
    );
    actionCheck(ContentRevision::isValid($firstRevision), 'Revision wire format is invalid');
    actionCheck(
      ContentRevision::forRow($type, array_replace($row, ['id' => (string) $id])) ===
        $firstRevision,
      'PDO int/string identity must agree',
    );
    actionCheck(
      ContentRevision::forRow($type === 'post' ? 'page' : 'post', $row) !== $firstRevision,
      'Post/Page revision namespaces must differ',
    );
    foreach (
      [
        'title',
        'content',
        'excerpt',
        'keywords',
        'meta_description',
        'slug',
        'status',
        'author_id',
        'updated_at',
        'published_at',
        ...$type === 'post' ? ['image_url', 'category', 'scheduled_at'] : [],
      ]
      as $field
    ) {
      actionCheck(
        ContentRevision::forRow($type, array_replace($row, [$field => 'changed'])) !==
          $firstRevision,
        'Revision missed field ' . $type . '.' . $field,
      );
    }
    actionCheck(
      ContentRevision::forRow(
        $type,
        array_replace($row, ['views' => 999, 'author_name' => 'New display name']),
      ) === $firstRevision,
      'View counters/presentation labels must not cause edit conflicts',
    );

    $input['id'] = (string) $id;
    $input['baseUpdatedAt'] = $row['updated_at'];
    $input['baseRevision'] = $firstRevision;
    $tabA = array_replace($input, ['title' => 'Tab A wins', 'content' => '<p>Saved by A</p>']);
    $saved = $run($tabA);
    actionCheck(
      $saved['status'] === 200 && !empty($saved['body']['success']),
      'Tab A Save failed: ' . $saved['output'],
    );
    $winner = $read();
    actionCheck(
      $winner['updated_at'] === $row['updated_at'],
      'Same-second fixture must actually keep the same timestamp',
    );
    actionCheck(
      $winner['content'] === '<p>Saved by A</p>' && $winner['title'] === 'Tab A wins',
      'Tab A did not persist the intended content',
    );
    actionCheck(
      ($saved['body']['contentRevision'] ?? '') === ContentRevision::forRow($type, $winner) &&
        $saved['body']['contentRevision'] !== $firstRevision,
      'Update acknowledgement must advance even in the same second',
    );
    $auditCount = (int) $db->query('SELECT COUNT(*) FROM content_audit_logs')->fetchColumn();
    $tabB = array_replace($input, ['title' => 'Stale B', 'content' => '<p>Stale body from B</p>']);
    $rejected = $run($tabB);
    actionCheck(
      $rejected['status'] === 409 && !$rejected['fatal'],
      'Same-second stale Save must return 409: ' . $rejected['output'],
    );
    actionCheck($read() === $winner, 'Rejected Save overwrote stored content or metadata');
    actionCheck(
      (int) $db->query('SELECT COUNT(*) FROM content_audit_logs')->fetchColumn() === $auditCount,
      'Rejected Save wrote a success audit entry',
    );
    $negative = $run($tabB, ['withoutContentRevisionCheck' => true]);
    actionCheck(
      $negative['status'] === 200 && $read()['title'] === 'Stale B',
      'Removing revision comparison must reproduce the stale overwrite',
    );

    $fresh = array_replace($tabA, ['baseRevision' => $negative['body']['contentRevision']]);
    $reloaded = $run($fresh);
    actionCheck(
      $reloaded['status'] === 200 && $read()['title'] === 'Tab A wins',
      'Reloaded editor must be able to Save normally',
    );
    $fresh['baseRevision'] = $reloaded['body']['contentRevision'];
    $repeat = $run($fresh);
    actionCheck($repeat['status'] === 200, 'A no-op Save must remain valid');
    $unchanged = $read();
    foreach (['', 'fake', [], ['nested' => $firstRevision], 123, null] as $bad) {
      $result = $run(array_replace($fresh, ['baseRevision' => $bad]));
      actionCheck(
        $result['status'] === 400 && !$result['fatal'],
        'Malformed revision must fail cleanly',
      );
      actionCheck($read() === $unchanged, 'Malformed revision changed the record');
    }
    $legacy = $fresh;
    unset($legacy['baseRevision']);
    $legacy['baseUpdatedAt'] = '2026-11-21 12:34:56';
    actionCheck(
      $run($legacy)['status'] === 409,
      'Older clients must retain ordinary timestamp conflict protection',
    );
    $legacy['baseUpdatedAt'] = $unchanged['updated_at'];
    actionCheck(
      $run($legacy)['status'] === 200,
      'Matching timestamp legacy clients must remain compatible',
    );

    // Exercise actual read controllers: tokens use raw fields, not fallback excerpts/author aliases.
    $db->exec("UPDATE $table SET status='published',excerpt=NULL WHERE id=$id");
    if ($type === 'post') {
      $db->exec("UPDATE posts SET views=999 WHERE id=$id");
    }
    $currentRevision = ContentRevision::forRow($type, $read());
    $get = [
      'endpoint' => $type === 'post' ? 'get_post.php' : 'get_pages.php',
      'query' => ['id' => (string) $id],
      'publicationReady' => true,
    ];
    foreach (
      [
        ['id' => '1', 'role' => 'Root'],
        ['id' => '3', 'role' => 'Moderator'],
        ...$type === 'post' ? [['id' => '1', 'role' => 'Writer']] : [],
      ]
      as $actor
    ) {
      $result = actionRun($directory, [$get + ['actor' => $actor]])[0];
      $item = $type === 'post' ? $result['body']['post'] ?? [] : $result['body']['pages'][0] ?? [];
      actionCheck(
        $result['status'] === 200 && ($item['contentRevision'] ?? '') === $currentRevision,
        'Staff detail revision disagrees with Save row: ' . $result['output'],
      );
    }
    foreach ([['guest' => true], ['actor' => ['id' => '2', 'role' => 'Member']]] as $identity) {
      $result = actionRun($directory, [$get + $identity])[0];
      $item = $type === 'post' ? $result['body']['post'] ?? [] : $result['body']['pages'][0] ?? [];
      actionCheck(
        $result['status'] === 200 && !isset($item['contentRevision']),
        'Public detail reads must omit editor version metadata: ' . $result['output'],
      );
    }
    if ($type === 'page') {
      foreach ([[], ['view' => 'menu', 'id' => (string) $id]] as $query) {
        $result = actionRun($directory, [array_replace($get, ['query' => $query])])[0];
        actionCheck(
          $result['status'] === 200 && !isset($result['body']['pages'][0]['contentRevision']),
          'Collection/menu reads must not hash content revisions',
        );
      }
    }
    if ($type === 'post') {
      $originalDate = $read()['created_at'];
      $db->exec("UPDATE posts SET created_at=NULL WHERE id=$id");
      $legacyDateRead = actionRun($directory, [$get + ['guest' => true]])[0];
      actionCheck(
        $legacyDateRead['status'] === 200 &&
          ($legacyDateRead['body']['post']['created_at'] ?? null) === '' &&
          ($legacyDateRead['body']['post']['updated_at'] ?? '') !== '',
        'The detail API must not invent a creation date for legacy permalinks',
      );
      $db->prepare('UPDATE posts SET created_at=? WHERE id=?')->execute([$originalDate, $id]);

      // A status-only acknowledgement must never bless content A has not read.
      $resetReview = static function () use ($db, $id): void {
        $db->exec(
          "UPDATE posts SET title='Original A',content='<p>Original A</p>',status='pending_review' WHERE id=$id",
        );
      };
      $resetReview();
      $review = array_replace($input, [
        'title' => 'Original A',
        'content' => '<p>Original A</p>',
        'status' => 'pending_review',
        'workflowAction' => 'save_review',
        'expectedStatus' => 'pending_review',
        'baseRevision' => ContentRevision::forRow('post', $read()),
      ]);
      $b = $run(array_replace($review, ['title' => 'NEW B', 'content' => '<p>NEW B</p>']));
      actionCheck($b['status'] === 200, 'B review Save failed: ' . $b['output']);
      $bRow = $read();
      $aTransition = array_replace($review, [
        'status' => 'draft',
        'workflowAction' => 'return_draft',
      ]);
      $a = $run($aTransition);
      actionCheck(
        $a['status'] === 409 && $read() === $bRow,
        'Stale status-only action must not return a fresh version for unseen content',
      );
      $a = $run($aTransition, ['withoutContentRevisionCheck' => true]);
      actionCheck(
        $a['status'] === 200 && $read()['title'] === 'NEW B',
        'Status-only mutation control must retain B content',
      );
      $nextA = array_replace($aTransition, [
        'expectedStatus' => 'draft',
        'workflowAction' => 'save_draft',
        'baseRevision' => $a['body']['contentRevision'],
      ]);
      actionCheck(
        $run($nextA)['status'] === 200 && $read()['title'] === 'Original A',
        'Skipping only the status revision check must reproduce the later stale overwrite',
      );
      $resetReview();
      $freshTransition = array_replace($aTransition, [
        'baseRevision' => ContentRevision::forRow('post', $read()),
      ]);
      actionCheck(
        $run($freshTransition)['status'] === 200 && $read()['status'] === 'draft',
        'Current version status-only transition must remain valid',
      );
      $resetReview();
      unset($aTransition['baseRevision']);
      $legacyTransition = $run($aTransition);
      actionCheck(
        $legacyTransition['status'] === 200 && $read()['content'] === '<p>Original A</p>',
        'Legacy/list status-only transition must preserve stored content',
      );
    }
  }
}
