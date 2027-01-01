<?php
/**
 * VonCMS - Database Schema Definitions
 * The tables, columns, indexes and keys that the current release expects.
 * schema_repair_helper.php compares a site with these definitions and repairs the differences.
 */

if (
  is_string($_SERVER['SCRIPT_FILENAME'] ?? null) &&
  realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)
) {
  http_response_code(403);
  exit('Forbidden');
}
require_once __DIR__ . '/activity/schema.php';

/** @return array<string, list<array{name: string, columns: list<string>, unique: bool, type?: string}>> */
function voncms_schema_runtime_index_specs(): array
{
  return [
    'media_offload_config' => [
      ['name' => 'unique_offload_config_id', 'columns' => ['id'], 'unique' => true],
    ],
    'media_offload_objects' => [
      [
        'name' => 'unique_offload_batch_path',
        'columns' => ['batch_id', 'logical_path'],
        'unique' => true,
      ],
      ['name' => 'unique_offload_logical_path', 'columns' => ['logical_path'], 'unique' => true],
      [
        'name' => 'unique_offload_object_key',
        'columns' => ['storage_id', 'object_key'],
        'unique' => true,
      ],
      ['name' => 'idx_offload_media', 'columns' => ['media_id'], 'unique' => false],
      ['name' => 'idx_offload_source', 'columns' => ['source_path'], 'unique' => false],
    ],
    'staff_activity_log' => [
      ['name' => 'unique_activity_request', 'columns' => ['request_key'], 'unique' => true],
      ['name' => 'idx_activity_date', 'columns' => ['created_at', 'id'], 'unique' => false],
      [
        'name' => 'idx_activity_actor',
        'columns' => ['actor_user_id', 'created_at'],
        'unique' => false,
      ],
    ],
    'user_ai_keys' => [
      ['name' => 'unique_user_ai_key', 'columns' => ['user_id', 'provider'], 'unique' => true],
    ],
    'calendar_events' => [
      ['name' => 'idx_calendar_window', 'columns' => ['starts_at', 'ends_at'], 'unique' => false],
      ['name' => 'unique_calendar_request', 'columns' => ['request_key'], 'unique' => true],
    ],
    'calendar_event_audit' => [
      ['name' => 'unique_calendar_audit_request', 'columns' => ['request_key'], 'unique' => true],
      ['name' => 'idx_calendar_audit_date', 'columns' => ['created_at', 'id'], 'unique' => false],
    ],
    'remember_tokens' => [
      ['name' => 'selector', 'columns' => ['selector'], 'unique' => true],
      ['name' => 'idx_remember_user', 'columns' => ['user_id'], 'unique' => false],
      ['name' => 'idx_remember_expires', 'columns' => ['expires_at'], 'unique' => false],
    ],
    'analytics_sessions' => [
      ['name' => 'unique_analytics_browser', 'columns' => ['visitor_hash'], 'unique' => true],
      ['name' => 'idx_analytics_session_expiry', 'columns' => ['expires_at'], 'unique' => false],
    ],
    'analytics' => [
      ['name' => 'idx_date', 'columns' => ['visit_date'], 'unique' => false],
      ['name' => 'idx_ip_date', 'columns' => ['ip_hash', 'visit_date'], 'unique' => false],
    ],
    'post_daily_views' => [
      ['name' => 'unique_post_daily', 'columns' => ['post_id', 'view_date'], 'unique' => true],
      ['name' => 'idx_post_daily_date', 'columns' => ['view_date', 'post_id'], 'unique' => false],
    ],
    'comment_likes' => [
      ['name' => 'unique_comment_like', 'columns' => ['comment_id', 'user_id'], 'unique' => true],
      ['name' => 'idx_comment_likes_comment', 'columns' => ['comment_id'], 'unique' => false],
      ['name' => 'idx_comment_likes_user', 'columns' => ['user_id'], 'unique' => false],
    ],
    'content_audit_logs' => [
      ['name' => 'idx_content_audit_date', 'columns' => ['created_at', 'id'], 'unique' => false],
      [
        'name' => 'idx_content_lookup',
        'columns' => ['content_type', 'content_id', 'created_at'],
        'unique' => false,
      ],
      ['name' => 'idx_actor_user', 'columns' => ['actor_user_id'], 'unique' => false],
      ['name' => 'idx_action', 'columns' => ['action'], 'unique' => false],
    ],
    'security_logs' => [
      ['name' => 'idx_security_timestamp', 'columns' => ['created_at'], 'unique' => false],
      ['name' => 'idx_security_ip', 'columns' => ['ip_address'], 'unique' => false],
      ['name' => 'idx_security_event', 'columns' => ['event_type'], 'unique' => false],
    ],
  ];
}

/** @return array<string, list<array{name: string, column: string, referenced_table: string, referenced_column: string, delete_rule: string}>> */
function voncms_schema_runtime_foreign_key_specs(): array
{
  return [
    'media_offload_objects' => [
      [
        'name' => 'fk_offload_media',
        'column' => 'media_id',
        'referenced_table' => 'media',
        'referenced_column' => 'id',
        'delete_rule' => 'RESTRICT',
      ],
    ],
    'user_ai_keys' => [
      [
        'name' => 'fk_user_ai_key_user',
        'column' => 'user_id',
        'referenced_table' => 'users',
        'referenced_column' => 'id',
        'delete_rule' => 'CASCADE',
      ],
    ],
    'remember_tokens' => [
      [
        'name' => 'fk_remember_tokens_user',
        'column' => 'user_id',
        'referenced_table' => 'users',
        'referenced_column' => 'id',
        'delete_rule' => 'CASCADE',
      ],
    ],
    'comment_likes' => [
      [
        'name' => 'fk_comment_likes_comment',
        'column' => 'comment_id',
        'referenced_table' => 'comments',
        'referenced_column' => 'id',
        'delete_rule' => 'CASCADE',
      ],
      [
        'name' => 'fk_comment_likes_user',
        'column' => 'user_id',
        'referenced_table' => 'users',
        'referenced_column' => 'id',
        'delete_rule' => 'CASCADE',
      ],
    ],
  ];
}

/** @return array<string, array{column: string, type: string}> */
function voncms_schema_runtime_identity_specs(): array
{
  return [
    'staff_activity_log' => ['column' => 'id', 'type' => 'bigint unsigned'],
    'user_ai_keys' => ['column' => 'id', 'type' => 'bigint unsigned'],
    'calendar_events' => ['column' => 'id', 'type' => 'int'],
    'calendar_event_audit' => ['column' => 'id', 'type' => 'bigint unsigned'],
    'remember_tokens' => ['column' => 'id', 'type' => 'bigint unsigned'],
    'analytics' => ['column' => 'id', 'type' => 'bigint'],
    'comment_likes' => ['column' => 'id', 'type' => 'int'],
    'content_audit_logs' => ['column' => 'id', 'type' => 'bigint unsigned'],
    'security_logs' => ['column' => 'id', 'type' => 'int'],
  ];
}

/** @return array<string, array{definition: string, type: string, nullable: bool, default: string|null}> */
function voncms_schema_auth_column_specs(): array
{
  return [
    'email_verified' => [
      'definition' => 'TINYINT(1) DEFAULT 0',
      'type' => 'tinyint',
      'nullable' => true,
      'default' => '0',
    ],
    'display_name' => [
      'definition' => 'VARCHAR(100) DEFAULT NULL',
      'type' => 'varchar(100)',
      'nullable' => true,
      'default' => null,
    ],
    'verification_token' => [
      'definition' => 'VARCHAR(64) DEFAULT NULL',
      'type' => 'varchar(64)',
      'nullable' => true,
      'default' => null,
    ],
    'verification_token_expires' => [
      'definition' => 'DATETIME DEFAULT NULL',
      'type' => 'datetime',
      'nullable' => true,
      'default' => null,
    ],
    'reset_token' => [
      'definition' => 'VARCHAR(64) DEFAULT NULL',
      'type' => 'varchar(64)',
      'nullable' => true,
      'default' => null,
    ],
    'reset_token_expires' => [
      'definition' => 'DATETIME DEFAULT NULL',
      'type' => 'datetime',
      'nullable' => true,
      'default' => null,
    ],
  ];
}

/**
 * Columns compared letter by letter. On most servers two uploads may differ only in capitals, so
 * a case-insensitive match could remove the other image from remote storage.
 *
 * @return array<string, array<string, string>>
 */
function voncms_schema_exact_text_columns(): array
{
  return [
    'media_offload_objects' => [
      'logical_path' => 'VARCHAR(255)',
      'source_path' => 'VARCHAR(255)',
      'object_key' => 'VARCHAR(240)',
      'delivery_url' => 'VARCHAR(255)',
    ],
  ];
}

/** @return array<string, array{table: string, columns: list<string>}> */
function voncms_schema_capability_manifest(): array
{
  return [
    'media_offload_config' => [
      'table' => 'media_offload_config',
      'columns' => [
        'id',
        'enabled',
        'provider',
        'endpoint',
        'region',
        'account_id',
        'bucket',
        'installation_id',
        'site_binding',
        'remove_local',
        'delivery_origin',
        'encrypted_credentials',
        'revision',
      ],
    ],
    'media_offload_objects' => [
      'table' => 'media_offload_objects',
      'columns' => [
        'batch_id',
        'media_id',
        'logical_path',
        'source_path',
        'width',
        'image_width',
        'image_height',
        'storage_id',
        'object_key',
        'delivery_url',
        'bytes',
        'mime',
        'sha256',
        'write_id',
        'part_count',
        'state',
      ],
    ],
    'staff_activity_log' => [
      'table' => 'staff_activity_log',
      'columns' => array_keys(voncms_activity_column_specs()),
    ],
    'settings_audit_identity' => [
      'table' => 'settings_audit_log',
      'columns' => ['actor_username', 'actor_role'],
    ],
    'personal_ai_keys' => [
      'table' => 'user_ai_keys',
      'columns' => ['id', 'user_id', 'provider', 'encrypted_key', 'saved_at', 'expires_at'],
    ],
    'calendar_events' => [
      'table' => 'calendar_events',
      'columns' => [
        'id',
        'title',
        'notes',
        'starts_at',
        'ends_at',
        'all_day',
        'created_by',
        'request_key',
        'version',
        'created_at',
        'updated_at',
      ],
    ],
    'calendar_event_audit' => [
      'table' => 'calendar_event_audit',
      'columns' => [
        'id',
        'event_id',
        'action',
        'actor_id',
        'actor_name',
        'event_version',
        'request_key',
        'created_at',
      ],
    ],
    'registration' => [
      'table' => 'users',
      'columns' => [
        'email_verified',
        'display_name',
        'verification_token',
        'verification_token_expires',
      ],
    ],
    'password_reset' => [
      'table' => 'users',
      'columns' => ['reset_token', 'reset_token_expires'],
    ],
    'profile_display_name' => [
      'table' => 'users',
      'columns' => ['display_name'],
    ],
    'remember_tokens' => [
      'table' => 'remember_tokens',
      'columns' => [
        'id',
        'user_id',
        'selector',
        'token_hash',
        'expires_at',
        'last_used_at',
        'created_at',
      ],
    ],
    'analytics' => [
      'table' => 'analytics',
      'columns' => [
        'id',
        'page_url',
        'referrer',
        'user_agent',
        'ip_hash',
        'visit_date',
        'visit_time',
        'created_at',
      ],
    ],
    'analytics_measurement' => [
      'table' => 'analytics',
      'columns' => ['measurement_mode'],
    ],
    'analytics_sessions' => [
      'table' => 'analytics_sessions',
      'columns' => ['visitor_hash', 'last_seen', 'expires_at'],
    ],
    'post_daily_views' => [
      'table' => 'post_daily_views',
      'columns' => ['post_id', 'view_date', 'views'],
    ],
    'comment_likes' => [
      'table' => 'comment_likes',
      'columns' => ['id', 'comment_id', 'user_id', 'created_at'],
    ],
    'content_audit' => [
      'table' => 'content_audit_logs',
      'columns' => [
        'id',
        'content_type',
        'content_id',
        'action',
        'actor_user_id',
        'actor_username',
        'actor_role',
        'summary',
        'context_json',
        'created_at',
      ],
    ],
    'security_logs' => [
      'table' => 'security_logs',
      'columns' => [
        'id',
        'event_type',
        'ip_address',
        'user_agent',
        'endpoint',
        'severity',
        'details',
        'blocked',
        'created_at',
      ],
    ],
  ];
}

/** @return list<string> */
function voncms_schema_core_repair_tables(): array
{
  return [
    'users',
    'posts',
    'pages',
    'media',
    'comments',
    'contact_forms',
    'contact_submissions',
    'newsletter_subscribers',
    'settings',
    'settings_audit_log',
    'redirects',
  ];
}

/** @return array<string, array<string, array{definition: string, type: string, nullable?: bool, default?: string|null, allow_populated_modify?: string}>> */
function voncms_schema_core_column_specs(): array
{
  return [
    'media' => [
      'filetype' => [
        'definition' => 'VARCHAR(100) DEFAULT NULL',
        'type' => 'varchar(100)',
        'nullable' => true,
        'default' => null,
      ],
      'filesize' => [
        'definition' => 'BIGINT DEFAULT 0',
        'type' => 'bigint',
        'nullable' => true,
        'default' => '0',
        'allow_populated_modify' => 'integer-widen',
      ],
      'alt_text' => [
        'definition' => 'VARCHAR(255) DEFAULT NULL',
        'type' => 'varchar(255)',
        'nullable' => true,
        'default' => null,
      ],
      'caption' => [
        'definition' => 'TEXT NULL',
        'type' => 'text',
        'nullable' => true,
        'default' => null,
      ],
      'description' => [
        'definition' => 'TEXT NULL',
        'type' => 'text',
        'nullable' => true,
        'default' => null,
      ],
      'created_at' => [
        'definition' => 'DATETIME DEFAULT CURRENT_TIMESTAMP',
        'type' => 'datetime',
        'nullable' => true,
        'default' => 'current_timestamp',
      ],
    ],
    'users' => [
      'bio' => [
        'definition' => 'TEXT NULL',
        'type' => 'text',
        'nullable' => true,
        'default' => null,
      ],
      'avatar' => [
        'definition' => 'VARCHAR(255) DEFAULT NULL',
        'type' => 'varchar(255)',
        'nullable' => true,
        'default' => null,
      ],
    ],
    'posts' => [
      'scheduled_at' => [
        'definition' => 'DATETIME DEFAULT NULL',
        'type' => 'datetime',
        'nullable' => true,
        'default' => null,
      ],
      'published_at' => [
        'definition' => 'DATETIME DEFAULT NULL',
        'type' => 'datetime',
        'nullable' => true,
        'default' => null,
      ],
      'excerpt' => ['definition' => 'TEXT NULL', 'type' => 'text', 'nullable' => true],
      'views' => [
        'definition' => 'BIGINT DEFAULT 0',
        'type' => 'bigint',
        'nullable' => true,
        'default' => '0',
        'allow_populated_modify' => 'integer-widen',
      ],
    ],
    'settings' => [
      'is_public' => [
        'definition' => 'BOOLEAN DEFAULT TRUE',
        'type' => 'tinyint',
        'nullable' => true,
        'default' => '1',
      ],
      'description' => [
        'definition' => 'VARCHAR(255) DEFAULT NULL',
        'type' => 'varchar(255)',
        'nullable' => true,
        'default' => null,
      ],
      'default_value' => [
        'definition' => 'LONGTEXT NULL',
        'type' => 'longtext',
        'nullable' => true,
        'default' => null,
      ],
      'created_by' => [
        'definition' => 'INT DEFAULT NULL',
        'type' => 'int',
        'nullable' => true,
        'default' => null,
      ],
      'updated_by' => [
        'definition' => 'INT DEFAULT NULL',
        'type' => 'int',
        'nullable' => true,
        'default' => null,
      ],
    ],
    'pages' => [
      'author' => [
        'definition' => 'VARCHAR(100) DEFAULT NULL',
        'type' => 'varchar(100)',
        'nullable' => true,
        'default' => null,
      ],
      'published_at' => [
        'definition' => 'DATETIME DEFAULT NULL',
        'type' => 'datetime',
        'nullable' => true,
        'default' => null,
      ],
      'views' => [
        'definition' => 'BIGINT DEFAULT 0',
        'type' => 'bigint',
        'nullable' => true,
        'default' => '0',
        'allow_populated_modify' => 'integer-widen',
      ],
      'featured_image' => [
        'definition' => 'VARCHAR(255) DEFAULT NULL',
        'type' => 'varchar(255)',
        'nullable' => true,
        'default' => null,
      ],
    ],
    'comments' => [
      'parent_id' => [
        'definition' => 'INT DEFAULT NULL',
        'type' => 'int',
        'nullable' => true,
        'default' => null,
      ],
      'likes' => [
        'definition' => 'INT DEFAULT 0',
        'type' => 'int',
        'nullable' => true,
        'default' => '0',
      ],
      'user_avatar' => [
        'definition' => 'VARCHAR(255) DEFAULT NULL',
        'type' => 'varchar(255)',
        'nullable' => true,
        'default' => null,
      ],
    ],
    'newsletter_subscribers' => [
      'unsubscribed_at' => [
        'definition' => 'DATETIME NULL',
        'type' => 'datetime',
        'nullable' => true,
      ],
      'source' => [
        'definition' => "VARCHAR(50) DEFAULT 'widget'",
        'type' => 'varchar(50)',
        'nullable' => true,
        'default' => 'widget',
      ],
    ],
  ];
}

/** @return array<string, list<array{name: string, columns: list<string>, unique: bool, type: string}>> */
function voncms_schema_core_index_specs(): array
{
  return [
    'settings' => [
      ['name' => 'idx_key', 'columns' => ['setting_key'], 'unique' => false, 'type' => 'BTREE'],
      ['name' => 'idx_public', 'columns' => ['is_public'], 'unique' => false, 'type' => 'BTREE'],
      ['name' => 'idx_updated', 'columns' => ['updated_at'], 'unique' => false, 'type' => 'BTREE'],
      ['name' => 'idx_version', 'columns' => ['version'], 'unique' => false, 'type' => 'BTREE'],
    ],
    'posts' => [
      [
        'name' => 'idx_scheduled',
        'columns' => ['status', 'scheduled_at'],
        'unique' => false,
        'type' => 'BTREE',
      ],
      ['name' => 'idx_category', 'columns' => ['category'], 'unique' => false, 'type' => 'BTREE'],
    ],
    'comments' => [
      ['name' => 'idx_post_id', 'columns' => ['post_id'], 'unique' => false, 'type' => 'BTREE'],
      ['name' => 'idx_status', 'columns' => ['status'], 'unique' => false, 'type' => 'BTREE'],
      [
        'name' => 'idx_created_at',
        'columns' => ['created_at'],
        'unique' => false,
        'type' => 'BTREE',
      ],
    ],
    'pages' => [
      ['name' => 'idx_status', 'columns' => ['status'], 'unique' => false, 'type' => 'BTREE'],
    ],
    'media' => [
      ['name' => 'idx_filename', 'columns' => ['filename'], 'unique' => false, 'type' => 'BTREE'],
      [
        'name' => 'idx_uploaded_at',
        'columns' => ['uploaded_at'],
        'unique' => false,
        'type' => 'BTREE',
      ],
    ],
  ];
}

/** @return array<string, list<array{name: string, column: string, referenced_table: string, referenced_column: string, delete_rule: string}>> */
function voncms_schema_core_foreign_key_specs(): array
{
  return [
    'settings' => [
      [
        'name' => 'fk_settings_created_by',
        'column' => 'created_by',
        'referenced_table' => 'users',
        'referenced_column' => 'id',
        'delete_rule' => 'SET NULL',
      ],
      [
        'name' => 'fk_settings_updated_by',
        'column' => 'updated_by',
        'referenced_table' => 'users',
        'referenced_column' => 'id',
        'delete_rule' => 'SET NULL',
      ],
    ],
    'contact_submissions' => [
      [
        'name' => 'fk_contact_submissions_form',
        'column' => 'form_id',
        'referenced_table' => 'contact_forms',
        'referenced_column' => 'id',
        'delete_rule' => 'SET NULL',
      ],
    ],
  ];
}

/** @return array<string, string> */
function voncms_schema_runtime_table_sql(): array
{
  return [
    'media_offload_config' => "CREATE TABLE IF NOT EXISTS media_offload_config (
      id INT NOT NULL PRIMARY KEY,
      enabled TINYINT(1) NOT NULL DEFAULT 0,
      provider VARCHAR(16) NOT NULL DEFAULT 'r2',
      endpoint VARCHAR(255) NOT NULL,
      region VARCHAR(64) NOT NULL DEFAULT 'auto',
      account_id CHAR(32) NOT NULL,
      bucket VARCHAR(63) NOT NULL,
      installation_id CHAR(32) NOT NULL,
      site_binding CHAR(64) NOT NULL DEFAULT '',
      remove_local TINYINT(1) NOT NULL DEFAULT 0,
      delivery_origin VARCHAR(255) NOT NULL,
      encrypted_credentials TEXT NOT NULL,
      revision CHAR(32) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    'media_offload_objects' => "CREATE TABLE IF NOT EXISTS media_offload_objects (
      batch_id CHAR(32) NOT NULL,
      media_id INT NULL,
      logical_path VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
      source_path VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
      width INT NOT NULL,
      image_width INT NOT NULL DEFAULT 0,
      image_height INT NOT NULL DEFAULT 0,
      storage_id CHAR(64) NOT NULL,
      object_key VARCHAR(240) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
      delivery_url VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
      bytes BIGINT NOT NULL,
      mime VARCHAR(100) NOT NULL,
      sha256 CHAR(64) NOT NULL,
      write_id CHAR(32) NOT NULL,
      part_count INT NOT NULL,
      state VARCHAR(16) NOT NULL,
      PRIMARY KEY (batch_id, logical_path),
      UNIQUE KEY unique_offload_logical_path (logical_path),
      UNIQUE KEY unique_offload_object_key (storage_id,object_key),
      INDEX idx_offload_media (media_id),
      INDEX idx_offload_source (source_path),
      CONSTRAINT fk_offload_media FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    'staff_activity_log' => voncms_activity_schema_sql(),
    'user_ai_keys' => "CREATE TABLE IF NOT EXISTS user_ai_keys (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      user_id INT NOT NULL,
      provider VARCHAR(32) NOT NULL DEFAULT 'gemini',
      encrypted_key TEXT NOT NULL,
      saved_at DATETIME NOT NULL,
      expires_at DATETIME DEFAULT NULL,
      UNIQUE KEY unique_user_ai_key (user_id, provider),
      CONSTRAINT fk_user_ai_key_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    'calendar_events' => "CREATE TABLE IF NOT EXISTS calendar_events (
      id INT AUTO_INCREMENT PRIMARY KEY,
      title VARCHAR(200) NOT NULL,
      notes TEXT NOT NULL,
      starts_at DATETIME NOT NULL,
      ends_at DATETIME NOT NULL,
      all_day TINYINT(1) NOT NULL DEFAULT 0,
      created_by INT NOT NULL,
      request_key CHAR(36) NOT NULL,
      version INT NOT NULL DEFAULT 1,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      UNIQUE KEY unique_calendar_request (request_key),
      INDEX idx_calendar_window (starts_at, ends_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    'calendar_event_audit' => "CREATE TABLE IF NOT EXISTS calendar_event_audit (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      event_id INT NOT NULL,
      action VARCHAR(12) NOT NULL,
      actor_id INT NOT NULL,
      actor_name VARCHAR(100) NOT NULL,
      event_version INT NOT NULL,
      request_key CHAR(36) DEFAULT NULL,
      created_at DATETIME NOT NULL,
      UNIQUE KEY unique_calendar_audit_request (request_key),
      INDEX idx_calendar_audit_date (created_at, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    'post_daily_views' => "CREATE TABLE IF NOT EXISTS post_daily_views (
      post_id INT NOT NULL,
      view_date DATE NOT NULL,
      views BIGINT UNSIGNED NOT NULL DEFAULT 0,
      PRIMARY KEY (post_id, view_date),
      INDEX idx_post_daily_date (view_date, post_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    'remember_tokens' => "CREATE TABLE IF NOT EXISTS remember_tokens (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      user_id INT NOT NULL,
      selector CHAR(24) NOT NULL UNIQUE,
      token_hash CHAR(64) NOT NULL,
      expires_at DATETIME NOT NULL,
      last_used_at DATETIME DEFAULT NULL,
      created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_remember_user (user_id),
      INDEX idx_remember_expires (expires_at),
      FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    'analytics_sessions' => "CREATE TABLE IF NOT EXISTS analytics_sessions (
      visitor_hash CHAR(64) NOT NULL,
      last_seen BIGINT NOT NULL DEFAULT 0,
      expires_at BIGINT NOT NULL DEFAULT 0,
      UNIQUE KEY unique_analytics_browser (visitor_hash),
      INDEX idx_analytics_session_expiry (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    'analytics' => "CREATE TABLE IF NOT EXISTS analytics (
      id BIGINT AUTO_INCREMENT PRIMARY KEY,
      page_url VARCHAR(500),
      referrer VARCHAR(500),
      user_agent TEXT,
      ip_hash VARCHAR(64) COMMENT 'SHA256 identity hash; meaning follows measurement_mode',
      measurement_mode VARCHAR(16) NOT NULL DEFAULT 'strict',
      visit_date DATE,
      visit_time TIME,
      created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_date (visit_date),
      INDEX idx_ip_date (ip_hash, visit_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    'comment_likes' => "CREATE TABLE IF NOT EXISTS comment_likes (
      id INT AUTO_INCREMENT PRIMARY KEY,
      comment_id INT NOT NULL,
      user_id INT NOT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      UNIQUE KEY unique_comment_like (comment_id, user_id),
      INDEX idx_comment_likes_comment (comment_id),
      INDEX idx_comment_likes_user (user_id),
      FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE,
      FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    'content_audit_logs' => "CREATE TABLE IF NOT EXISTS content_audit_logs (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      content_type ENUM('post', 'page') NOT NULL,
      content_id BIGINT UNSIGNED NOT NULL,
      action VARCHAR(32) NOT NULL,
      actor_user_id BIGINT UNSIGNED NULL,
      actor_username VARCHAR(255) NOT NULL DEFAULT '',
      actor_role VARCHAR(64) NOT NULL DEFAULT '',
      summary VARCHAR(255) NOT NULL DEFAULT '',
      context_json LONGTEXT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_content_lookup (content_type, content_id, created_at),
      INDEX idx_content_audit_date (created_at, id),
      INDEX idx_actor_user (actor_user_id),
      INDEX idx_action (action)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    'security_logs' => "CREATE TABLE IF NOT EXISTS security_logs (
      id INT AUTO_INCREMENT PRIMARY KEY,
      event_type VARCHAR(50) NOT NULL,
      ip_address VARCHAR(45) NOT NULL,
      user_agent TEXT,
      endpoint VARCHAR(255),
      severity VARCHAR(20) NOT NULL,
      details TEXT,
      blocked TINYINT(1) DEFAULT 1,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_security_timestamp (created_at),
      INDEX idx_security_ip (ip_address),
      INDEX idx_security_event (event_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
  ];
}

/** @return array<string, array<string, array{definition: string, type: string, nullable?: bool, default?: string|null, safe?: bool}>> */
function voncms_schema_runtime_column_specs(): array
{
  return [
    'staff_activity_log' => voncms_activity_column_specs(),
    'settings_audit_log' => [
      'actor_username' => [
        'definition' => "VARCHAR(255) NOT NULL DEFAULT ''",
        'type' => 'varchar(255)',
        'nullable' => false,
        'default' => '',
        'safe' => true,
      ],
      'actor_role' => [
        'definition' => "VARCHAR(64) NOT NULL DEFAULT ''",
        'type' => 'varchar(64)',
        'nullable' => false,
        'default' => '',
        'safe' => true,
      ],
    ],
    'user_ai_keys' => [
      'id' => [
        'definition' => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
        'type' => 'bigint unsigned',
        'safe' => false,
      ],
      'user_id' => [
        'definition' => 'INT NOT NULL',
        'type' => 'int',
        'nullable' => false,
        'safe' => false,
      ],
      'provider' => [
        'definition' => "VARCHAR(32) NOT NULL DEFAULT 'gemini'",
        'type' => 'varchar(32)',
        'nullable' => false,
        'default' => 'gemini',
        'safe' => true,
      ],
      'encrypted_key' => [
        'definition' => 'TEXT NOT NULL',
        'type' => 'text',
        'nullable' => false,
        'safe' => false,
      ],
      'saved_at' => [
        'definition' => 'DATETIME NOT NULL',
        'type' => 'datetime',
        'nullable' => false,
        'safe' => false,
      ],
      'expires_at' => [
        'definition' => 'DATETIME DEFAULT NULL',
        'type' => 'datetime',
        'nullable' => true,
        'default' => null,
        'safe' => true,
      ],
    ],
    'analytics_sessions' => [
      'visitor_hash' => [
        'definition' => 'CHAR(64) NOT NULL',
        'type' => 'char(64)',
        'nullable' => false,
        'safe' => false,
      ],
      'last_seen' => [
        'definition' => 'BIGINT NOT NULL DEFAULT 0',
        'type' => 'bigint',
        'nullable' => false,
        'default' => '0',
        'safe' => true,
      ],
      'expires_at' => [
        'definition' => 'BIGINT NOT NULL DEFAULT 0',
        'type' => 'bigint',
        'nullable' => false,
        'default' => '0',
        'safe' => true,
      ],
    ],
    'calendar_events' => [
      'id' => [
        'definition' => 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY',
        'type' => 'int',
        'safe' => false,
      ],
      'title' => [
        'definition' => 'VARCHAR(200) NOT NULL',
        'type' => 'varchar(200)',
        'nullable' => false,
        'safe' => false,
      ],
      'notes' => [
        'definition' => 'TEXT NOT NULL',
        'type' => 'text',
        'nullable' => false,
        'safe' => false,
      ],
      'starts_at' => [
        'definition' => 'DATETIME NOT NULL',
        'type' => 'datetime',
        'nullable' => false,
        'safe' => false,
      ],
      'ends_at' => [
        'definition' => 'DATETIME NOT NULL',
        'type' => 'datetime',
        'nullable' => false,
        'safe' => false,
      ],
      'all_day' => [
        'definition' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'type' => 'tinyint',
        'nullable' => false,
        'default' => '0',
        'safe' => true,
      ],
      'created_by' => [
        'definition' => 'INT NOT NULL',
        'type' => 'int',
        'nullable' => false,
        'safe' => false,
      ],
      'request_key' => [
        'definition' => 'CHAR(36) NOT NULL',
        'type' => 'char(36)',
        'nullable' => false,
        'safe' => false,
      ],
      'version' => [
        'definition' => 'INT NOT NULL DEFAULT 1',
        'type' => 'int',
        'nullable' => false,
        'default' => '1',
        'safe' => true,
      ],
      'created_at' => [
        'definition' => 'DATETIME NOT NULL',
        'type' => 'datetime',
        'nullable' => false,
        'safe' => false,
      ],
      'updated_at' => [
        'definition' => 'DATETIME NOT NULL',
        'type' => 'datetime',
        'nullable' => false,
        'safe' => false,
      ],
    ],
    'calendar_event_audit' => [
      'id' => [
        'definition' => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
        'type' => 'bigint unsigned',
        'safe' => false,
      ],
      'event_id' => [
        'definition' => 'INT NOT NULL',
        'type' => 'int',
        'nullable' => false,
        'safe' => false,
      ],
      'action' => [
        'definition' => 'VARCHAR(12) NOT NULL',
        'type' => 'varchar(12)',
        'nullable' => false,
        'safe' => false,
      ],
      'actor_id' => [
        'definition' => 'INT NOT NULL',
        'type' => 'int',
        'nullable' => false,
        'safe' => false,
      ],
      'actor_name' => [
        'definition' => 'VARCHAR(100) NOT NULL',
        'type' => 'varchar(100)',
        'nullable' => false,
        'safe' => false,
      ],
      'event_version' => [
        'definition' => 'INT NOT NULL',
        'type' => 'int',
        'nullable' => false,
        'safe' => false,
      ],
      'request_key' => [
        'definition' => 'CHAR(36) DEFAULT NULL',
        'type' => 'char(36)',
        'nullable' => true,
        'default' => null,
        'safe' => true,
      ],
      'created_at' => [
        'definition' => 'DATETIME NOT NULL',
        'type' => 'datetime',
        'nullable' => false,
        'safe' => false,
      ],
    ],
    'post_daily_views' => [
      'post_id' => [
        'definition' => 'INT NOT NULL',
        'type' => 'int',
        'nullable' => false,
        'safe' => false,
      ],
      'view_date' => [
        'definition' => 'DATE NOT NULL',
        'type' => 'date',
        'nullable' => false,
        'safe' => false,
      ],
      'views' => [
        'definition' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
        'type' => 'bigint unsigned',
        'nullable' => false,
        'default' => '0',
        'safe' => true,
      ],
    ],
    'remember_tokens' => [
      'id' => [
        'definition' => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
        'type' => 'bigint unsigned',
        'safe' => false,
      ],
      'user_id' => [
        'definition' => 'INT NOT NULL',
        'type' => 'int',
        'nullable' => false,
        'safe' => false,
      ],
      'selector' => [
        'definition' => 'CHAR(24) NOT NULL',
        'type' => 'char(24)',
        'nullable' => false,
        'safe' => false,
      ],
      'token_hash' => [
        'definition' => 'CHAR(64) NOT NULL',
        'type' => 'char(64)',
        'nullable' => false,
        'safe' => false,
      ],
      'expires_at' => [
        'definition' => 'DATETIME NOT NULL',
        'type' => 'datetime',
        'nullable' => false,
        'safe' => false,
      ],
      'last_used_at' => [
        'definition' => 'DATETIME DEFAULT NULL',
        'type' => 'datetime',
        'nullable' => true,
        'default' => null,
        'safe' => true,
      ],
      'created_at' => [
        'definition' => 'DATETIME DEFAULT CURRENT_TIMESTAMP',
        'type' => 'datetime',
        'default' => 'current_timestamp',
        'safe' => true,
      ],
    ],
    'analytics' => [
      'id' => [
        'definition' => 'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY',
        'type' => 'bigint',
        'safe' => false,
      ],
      'page_url' => [
        'definition' => 'VARCHAR(500) DEFAULT NULL',
        'type' => 'varchar(500)',
        'nullable' => true,
        'default' => null,
        'safe' => true,
      ],
      'referrer' => [
        'definition' => 'VARCHAR(500) DEFAULT NULL',
        'type' => 'varchar(500)',
        'nullable' => true,
        'default' => null,
        'safe' => true,
      ],
      'user_agent' => [
        'definition' => 'TEXT NULL',
        'type' => 'text',
        'nullable' => true,
        'safe' => true,
      ],
      'measurement_mode' => [
        'definition' => "VARCHAR(16) NOT NULL DEFAULT 'strict'",
        'type' => 'varchar(16)',
        'nullable' => false,
        'default' => 'strict',
        'safe' => true,
      ],
      'ip_hash' => [
        'definition' => "VARCHAR(64) DEFAULT NULL COMMENT 'SHA256 hashed IP for privacy'",
        'type' => 'varchar(64)',
        'nullable' => true,
        'default' => null,
        'safe' => true,
      ],
      'visit_date' => [
        'definition' => 'DATE DEFAULT NULL',
        'type' => 'date',
        'nullable' => true,
        'default' => null,
        'safe' => true,
      ],
      'visit_time' => [
        'definition' => 'TIME DEFAULT NULL',
        'type' => 'time',
        'nullable' => true,
        'default' => null,
        'safe' => true,
      ],
      'created_at' => [
        'definition' => 'DATETIME DEFAULT CURRENT_TIMESTAMP',
        'type' => 'datetime',
        'default' => 'current_timestamp',
        'safe' => true,
      ],
    ],
    'comment_likes' => [
      'id' => [
        'definition' => 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY',
        'type' => 'int',
        'safe' => false,
      ],
      'comment_id' => [
        'definition' => 'INT NOT NULL',
        'type' => 'int',
        'nullable' => false,
        'safe' => false,
      ],
      'user_id' => [
        'definition' => 'INT NOT NULL',
        'type' => 'int',
        'nullable' => false,
        'safe' => false,
      ],
      'created_at' => [
        'definition' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
        'type' => 'timestamp',
        'default' => 'current_timestamp',
        'safe' => true,
      ],
    ],
    'content_audit_logs' => [
      'id' => [
        'definition' => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
        'type' => 'bigint unsigned',
        'safe' => false,
      ],
      'content_type' => [
        'definition' => "ENUM('post', 'page') NOT NULL",
        'type' => "enum('post','page')",
        'nullable' => false,
        'safe' => false,
      ],
      'content_id' => [
        'definition' => 'BIGINT UNSIGNED NOT NULL',
        'type' => 'bigint unsigned',
        'nullable' => false,
        'safe' => false,
      ],
      'action' => [
        'definition' => 'VARCHAR(32) NOT NULL',
        'type' => 'varchar(32)',
        'nullable' => false,
        'safe' => false,
      ],
      'actor_user_id' => [
        'definition' => 'BIGINT UNSIGNED DEFAULT NULL',
        'type' => 'bigint unsigned',
        'nullable' => true,
        'default' => null,
        'safe' => true,
      ],
      'actor_username' => [
        'definition' => "VARCHAR(255) NOT NULL DEFAULT ''",
        'type' => 'varchar(255)',
        'nullable' => false,
        'default' => '',
        'safe' => true,
      ],
      'actor_role' => [
        'definition' => "VARCHAR(64) NOT NULL DEFAULT ''",
        'type' => 'varchar(64)',
        'nullable' => false,
        'default' => '',
        'safe' => true,
      ],
      'summary' => [
        'definition' => "VARCHAR(255) NOT NULL DEFAULT ''",
        'type' => 'varchar(255)',
        'nullable' => false,
        'default' => '',
        'safe' => true,
      ],
      'context_json' => [
        'definition' => 'LONGTEXT NULL',
        'type' => 'longtext',
        'nullable' => true,
        'safe' => true,
      ],
      'created_at' => [
        'definition' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'type' => 'datetime',
        'nullable' => false,
        'default' => 'current_timestamp',
        'safe' => true,
      ],
    ],
    'security_logs' => [
      'id' => [
        'definition' => 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY',
        'type' => 'int',
        'safe' => false,
      ],
      'event_type' => [
        'definition' => 'VARCHAR(50) NOT NULL',
        'type' => 'varchar(50)',
        'nullable' => false,
        'safe' => false,
      ],
      'ip_address' => [
        'definition' => 'VARCHAR(45) NOT NULL',
        'type' => 'varchar(45)',
        'nullable' => false,
        'safe' => false,
      ],
      'user_agent' => [
        'definition' => 'TEXT NULL',
        'type' => 'text',
        'nullable' => true,
        'safe' => true,
      ],
      'endpoint' => [
        'definition' => 'VARCHAR(255) DEFAULT NULL',
        'type' => 'varchar(255)',
        'nullable' => true,
        'default' => null,
        'safe' => true,
      ],
      'severity' => [
        'definition' => 'VARCHAR(20) NOT NULL',
        'type' => 'varchar(20)',
        'nullable' => false,
        'safe' => false,
      ],
      'details' => [
        'definition' => 'TEXT NULL',
        'type' => 'text',
        'nullable' => true,
        'safe' => true,
      ],
      'blocked' => [
        'definition' => 'TINYINT(1) DEFAULT 1',
        'type' => 'tinyint',
        'default' => '1',
        'safe' => true,
      ],
      'created_at' => [
        'definition' => 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
        'type' => 'timestamp',
        'default' => 'current_timestamp',
        'safe' => true,
      ],
    ],
  ];
}

/** Optional performance indexes: never replace conflicting user-defined structures.
 * @return array<string, array<string, list<string>>>
 */
function voncms_schema_listing_index_specs(): array
{
  return [
    'posts' => [
      'idx_listing_order' => [
        'listing_at',
        'created_at',
        'id',
        'status',
        'scheduled_at',
        'category',
        'author_id',
      ],
      'idx_listing_category' => [
        'category',
        'listing_at',
        'created_at',
        'id',
        'status',
        'scheduled_at',
        'author_id',
      ],
      'idx_listing_author' => [
        'author_id',
        'listing_at',
        'created_at',
        'id',
        'status',
        'scheduled_at',
        'category',
      ],
      'idx_sitemap_order' => ['updated_at', 'id', 'status', 'scheduled_at'],
    ],
    'analytics' => [
      'idx_visit_window' => ['ip_hash', 'created_at'],
      'idx_visit_daily' => ['visit_date', 'ip_hash'],
    ],
  ];
}
