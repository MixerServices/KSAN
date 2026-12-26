PRAGMA foreign_keys=ON;
CREATE TABLE IF NOT EXISTS threads ( is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),id TEXT PRIMARY KEY,owner TEXT NOT NULL,created_at INTEGER NOT NULL,updated_at INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS thread_owner ON threads(owner,updated_at DESC);
CREATE TABLE IF NOT EXISTS turns ( is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY,thread_id TEXT NOT NULL REFERENCES threads(id) ON DELETE CASCADE,owner TEXT NOT NULL,
 request_id TEXT NOT NULL,message TEXT NOT NULL,state TEXT NOT NULL DEFAULT 'pending',result_json TEXT,context_json TEXT,
 created_at INTEGER NOT NULL,updated_at INTEGER NOT NULL,UNIQUE(owner,request_id)
);
CREATE INDEX IF NOT EXISTS turn_thread ON turns(owner,thread_id,id DESC);
CREATE TABLE IF NOT EXISTS quotas ( is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),key TEXT PRIMARY KEY,window_start INTEGER NOT NULL,count INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS leases( is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),token TEXT PRIMARY KEY,expires_at INTEGER NOT NULL);

-- Состояние доступности API не содержит ключа, URL прокси или текста ответа провайдера.
CREATE TABLE IF NOT EXISTS ai_circuits ( is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 key TEXT PRIMARY KEY,reason TEXT NOT NULL,open_until INTEGER NOT NULL,last_status INTEGER NOT NULL DEFAULT 0,
 failures INTEGER NOT NULL DEFAULT 1,updated_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS admin_users ( is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY,login TEXT NOT NULL UNIQUE,password_hash TEXT NOT NULL,name TEXT NOT NULL,
 is_root INTEGER NOT NULL DEFAULT 0 CHECK(is_root IN (0,1)),blocked INTEGER NOT NULL DEFAULT 0 CHECK(blocked IN (0,1)),
 permissions_json TEXT NOT NULL DEFAULT '[]' CHECK(json_valid(permissions_json)),
 must_change_password INTEGER NOT NULL DEFAULT 1 CHECK(must_change_password IN (0,1)),
 bootstrap_hash TEXT,auth_version INTEGER NOT NULL DEFAULT 1,created_at TEXT NOT NULL,updated_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS only_one_root ON admin_users(is_root) WHERE is_root=1;
CREATE TABLE IF NOT EXISTS admin_audit ( is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY,actor_id INTEGER,action TEXT NOT NULL,table_name TEXT,record_key TEXT,
 details_json TEXT NOT NULL DEFAULT '{}',created_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS admin_prompts ( is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 task TEXT PRIMARY KEY,content TEXT NOT NULL,revision INTEGER NOT NULL DEFAULT 1,updated_by INTEGER,
 created_at TEXT NOT NULL,updated_at TEXT NOT NULL
);

CREATE TRIGGER IF NOT EXISTS web_lock_threads_update BEFORE UPDATE ON threads WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_threads_delete BEFORE DELETE ON threads WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_turns_update BEFORE UPDATE ON turns WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_turns_delete BEFORE DELETE ON turns WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_quotas_update BEFORE UPDATE ON quotas WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_quotas_delete BEFORE DELETE ON quotas WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_leases_update BEFORE UPDATE ON leases WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_leases_delete BEFORE DELETE ON leases WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_ai_circuits_update BEFORE UPDATE ON ai_circuits WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_ai_circuits_delete BEFORE DELETE ON ai_circuits WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_admin_users_update BEFORE UPDATE ON admin_users WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_admin_users_delete BEFORE DELETE ON admin_users WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_admin_audit_update BEFORE UPDATE ON admin_audit WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_admin_audit_delete BEFORE DELETE ON admin_audit WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_admin_prompts_update BEFORE UPDATE ON admin_prompts WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_admin_prompts_delete BEFORE DELETE ON admin_prompts WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

-- UID перенаправляет только на зарегистрированный ref; произвольного параметра URL здесь нет.
CREATE TABLE IF NOT EXISTS outbound_routes (
 id INTEGER PRIMARY KEY, uid TEXT NOT NULL UNIQUE, ref TEXT NOT NULL UNIQUE,
 created_at INTEGER NOT NULL, is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1))
);
-- Уникальность за весь срок хранения счётчиков: один посетитель / сущность / тип события.
CREATE TABLE IF NOT EXISTS analytics_uniques (
 entity_type TEXT NOT NULL CHECK(entity_type IN ('platform','seller','product')),
 entity_id INTEGER NOT NULL, event_type TEXT NOT NULL CHECK(event_type IN ('view','click')),
 visitor_hash TEXT NOT NULL, first_seen INTEGER NOT NULL, last_seen INTEGER NOT NULL,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 PRIMARY KEY(entity_type,entity_id,event_type,visitor_hash)
) WITHOUT ROWID;
CREATE TABLE IF NOT EXISTS analytics_totals (
 entity_type TEXT NOT NULL, entity_id INTEGER NOT NULL,
 unique_views INTEGER NOT NULL DEFAULT 0, unique_clicks INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)), PRIMARY KEY(entity_type,entity_id)
) WITHOUT ROWID;
-- Короткоживущие хеши для диагностики; полные IP, cookie, User-Agent и ID сессий не пишутся.
CREATE TABLE IF NOT EXISTS analytics_observations (
 id INTEGER PRIMARY KEY, entity_type TEXT NOT NULL, entity_id INTEGER NOT NULL, event_type TEXT NOT NULL,
 visitor_hash TEXT NOT NULL, session_hash TEXT NOT NULL, ip_day_hash TEXT NOT NULL, route_uid TEXT,
 created_at INTEGER NOT NULL, is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1))
);
CREATE INDEX IF NOT EXISTS analytics_observation_age ON analytics_observations(created_at);
CREATE TRIGGER IF NOT EXISTS web_lock_outbound_routes_update BEFORE UPDATE ON outbound_routes WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_outbound_routes_delete BEFORE DELETE ON outbound_routes WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_analytics_uniques_update BEFORE UPDATE ON analytics_uniques WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_analytics_uniques_delete BEFORE DELETE ON analytics_uniques WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_analytics_totals_update BEFORE UPDATE ON analytics_totals WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_analytics_totals_delete BEFORE DELETE ON analytics_totals WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_analytics_observations_update BEFORE UPDATE ON analytics_observations WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_analytics_observations_delete BEFORE DELETE ON analytics_observations WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

-- Диагностика не хранит ключи, промпты, тексты пользователя и полные ответы API.
CREATE TABLE IF NOT EXISTS ai_events (
 id INTEGER PRIMARY KEY, provider TEXT NOT NULL, model TEXT NOT NULL,
 task TEXT NOT NULL, reason TEXT NOT NULL, http_status INTEGER NOT NULL DEFAULT 0,
 elapsed_ms INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL,
 is_edit_locked INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS ai_events_recent ON ai_events(created_at,id);
CREATE TABLE IF NOT EXISTS ai_formats (
 key TEXT PRIMARY KEY, format TEXT NOT NULL, expires_at INTEGER NOT NULL,
 is_edit_locked INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS admin_two_factor (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 admin_id INTEGER PRIMARY KEY REFERENCES admin_users(id) ON DELETE CASCADE,
 secret_enc TEXT NOT NULL,
 recovery_json TEXT NOT NULL CHECK(json_valid(recovery_json)),
 last_counter INTEGER NOT NULL DEFAULT -1,
 created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);

CREATE TRIGGER IF NOT EXISTS web_lock_admin_two_factor_update BEFORE UPDATE ON admin_two_factor WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_admin_two_factor_delete BEFORE DELETE ON admin_two_factor WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

-- v18: additive private state. No chat, ticket or attachment is part of the public catalogue.
CREATE TABLE IF NOT EXISTS ai_health (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 key TEXT PRIMARY KEY, reason TEXT NOT NULL DEFAULT 'unknown', http_status INTEGER NOT NULL DEFAULT 0,
 checked_at INTEGER NOT NULL DEFAULT 0, last_success INTEGER NOT NULL DEFAULT 0,
 next_probe_at INTEGER NOT NULL DEFAULT 0, lock_until INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS support_drafts (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 owner TEXT NOT NULL, thread_id TEXT NOT NULL, payload_json TEXT NOT NULL CHECK(json_valid(payload_json)),
 updated_at INTEGER NOT NULL, PRIMARY KEY(owner,thread_id)
);
CREATE TABLE IF NOT EXISTS support_tickets (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id TEXT PRIMARY KEY, owner TEXT NOT NULL, thread_id TEXT NOT NULL, request_id TEXT NOT NULL,
 category TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'new' CHECK(status IN ('new','in_progress','resolved','rejected')),
 messages_json TEXT NOT NULL CHECK(json_valid(messages_json)), context_json TEXT NOT NULL CHECK(json_valid(context_json)),
 targets_json TEXT NOT NULL CHECK(json_valid(targets_json)), urls_json TEXT NOT NULL DEFAULT '[]' CHECK(json_valid(urls_json)),
 admin_note TEXT NOT NULL DEFAULT '', version INTEGER NOT NULL DEFAULT 1, assigned_to INTEGER,
 created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, UNIQUE(owner,request_id)
);
CREATE INDEX IF NOT EXISTS support_queue ON support_tickets(status,updated_at DESC);
CREATE INDEX IF NOT EXISTS support_owner ON support_tickets(owner,created_at DESC);
CREATE TABLE IF NOT EXISTS admin_chat_messages (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY AUTOINCREMENT, admin_id INTEGER NOT NULL REFERENCES admin_users(id), request_id TEXT,
 role TEXT NOT NULL CHECK(role IN ('user','assistant','error')), content TEXT NOT NULL,
 attachments_json TEXT NOT NULL DEFAULT '[]' CHECK(json_valid(attachments_json)),
 created_at INTEGER NOT NULL, UNIQUE(admin_id,request_id,role)
);
CREATE INDEX IF NOT EXISTS admin_chat_history ON admin_chat_messages(admin_id,id DESC);
CREATE TABLE IF NOT EXISTS admin_chat_files (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id TEXT PRIMARY KEY, admin_id INTEGER NOT NULL REFERENCES admin_users(id), name TEXT NOT NULL,
 mime TEXT NOT NULL, bytes INTEGER NOT NULL, sha256 TEXT NOT NULL, created_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS reconciliation_previews (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id TEXT PRIMARY KEY, admin_id INTEGER NOT NULL REFERENCES admin_users(id), kind TEXT NOT NULL,
 payload_json TEXT NOT NULL CHECK(json_valid(payload_json)), created_at INTEGER NOT NULL,
 expires_at INTEGER NOT NULL, applied_at INTEGER
);

CREATE TRIGGER IF NOT EXISTS web_lock_ai_health_update BEFORE UPDATE ON ai_health WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_ai_health_delete BEFORE DELETE ON ai_health WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_support_drafts_update BEFORE UPDATE ON support_drafts WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_support_drafts_delete BEFORE DELETE ON support_drafts WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_support_tickets_update BEFORE UPDATE ON support_tickets WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_support_tickets_delete BEFORE DELETE ON support_tickets WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_admin_chat_messages_update BEFORE UPDATE ON admin_chat_messages WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_admin_chat_messages_delete BEFORE DELETE ON admin_chat_messages WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_admin_chat_files_update BEFORE UPDATE ON admin_chat_files WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_admin_chat_files_delete BEFORE DELETE ON admin_chat_files WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_reconciliation_previews_update BEFORE UPDATE ON reconciliation_previews WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_reconciliation_previews_delete BEFORE DELETE ON reconciliation_previews WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

-- v24: public wording, project addresses and safe AI diagnostics live in the private state DB.
CREATE TABLE IF NOT EXISTS vexa_texts (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 text_key TEXT NOT NULL,locale TEXT NOT NULL CHECK(locale IN ('ru','en')),content TEXT NOT NULL,
 updated_by INTEGER,updated_at INTEGER NOT NULL,PRIMARY KEY(text_key,locale)
);
CREATE TABLE IF NOT EXISTS vexa_site_settings (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 key TEXT PRIMARY KEY,value TEXT NOT NULL,updated_by INTEGER,updated_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS project_links (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY,uid TEXT NOT NULL UNIQUE,label_ru TEXT NOT NULL,label_en TEXT NOT NULL,
 kind TEXT NOT NULL CHECK(kind IN ('web','onion','telegram','project','other')),url TEXT NOT NULL,
 enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN (0,1)),available INTEGER NOT NULL DEFAULT 0 CHECK(available IN (0,1)),
 verified_at INTEGER,valid_until INTEGER,position INTEGER NOT NULL DEFAULT 0,
 updated_by INTEGER,updated_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS project_links_public ON project_links(enabled,available,position,id);
CREATE TABLE IF NOT EXISTS ai_event_details (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 event_id INTEGER PRIMARY KEY REFERENCES ai_events(id) ON DELETE CASCADE,details_json TEXT NOT NULL CHECK(json_valid(details_json))
);
CREATE TRIGGER IF NOT EXISTS web_lock_vexa_texts_update BEFORE UPDATE ON vexa_texts WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_vexa_texts_delete BEFORE DELETE ON vexa_texts WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_vexa_site_settings_update BEFORE UPDATE ON vexa_site_settings WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_vexa_site_settings_delete BEFORE DELETE ON vexa_site_settings WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_project_links_update BEFORE UPDATE ON project_links WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_project_links_delete BEFORE DELETE ON project_links WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_ai_event_details_update BEFORE UPDATE ON ai_event_details WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;
CREATE TRIGGER IF NOT EXISTS web_lock_ai_event_details_delete BEFORE DELETE ON ai_event_details WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

-- v27 per-address counters and encrypted media download jobs.
CREATE TABLE IF NOT EXISTS link_totals (
 ref TEXT PRIMARY KEY,
 owner_kind TEXT NOT NULL,
 owner_id INTEGER NOT NULL,
 views INTEGER NOT NULL DEFAULT 0,
 clicks INTEGER NOT NULL DEFAULT 0,
 unique_views INTEGER NOT NULL DEFAULT 0,
 unique_clicks INTEGER NOT NULL DEFAULT 0,
 updated_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS link_totals_owner ON link_totals(owner_kind,owner_id);
CREATE TABLE IF NOT EXISTS link_visitors (
 ref TEXT NOT NULL,
 event TEXT NOT NULL CHECK(event IN('view','click')),
 visitor_hash TEXT NOT NULL,
 first_seen INTEGER NOT NULL,
 last_seen INTEGER NOT NULL,
 PRIMARY KEY(ref,event,visitor_hash)
);

CREATE TABLE IF NOT EXISTS media_download_jobs (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 target_kind TEXT NOT NULL CHECK(target_kind IN('card','offer')),
 target_id INTEGER NOT NULL CHECK(target_id>0),
 platform_id INTEGER NOT NULL CHECK(platform_id>0),
 account_id INTEGER,
 status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN('pending','running','done','failed','expired','skipped')),
 payload TEXT,
 version INTEGER NOT NULL DEFAULT 1,
 attempts INTEGER NOT NULL DEFAULT 0,
 available_at INTEGER NOT NULL,
 expires_at INTEGER NOT NULL,
 lease_token TEXT,
 lease_until INTEGER,
 last_error TEXT,
 result_uid TEXT,
 created_at INTEGER NOT NULL,
 updated_at INTEGER NOT NULL,
 UNIQUE(target_kind,target_id)
);
CREATE INDEX IF NOT EXISTS media_jobs_due ON media_download_jobs(status,available_at,lease_until);
CREATE INDEX IF NOT EXISTS media_jobs_platform ON media_download_jobs(platform_id,status);

-- v32: durable public exchange rates, not part of the evictable search cache.
CREATE TABLE IF NOT EXISTS exchange_rate_snapshots (
 name TEXT PRIMARY KEY, payload TEXT CHECK(payload IS NULL OR json_valid(payload)),
 updated_at INTEGER, lock_owner TEXT, lock_until INTEGER
);

-- v37: short administrative operations; parser and backups have separate executors.
CREATE TABLE IF NOT EXISTS admin_operations (
 id TEXT PRIMARY KEY, type TEXT NOT NULL, payload_json TEXT NOT NULL DEFAULT '{}',
 dedupe_key TEXT NOT NULL, actor_id INTEGER NOT NULL REFERENCES admin_users(id),
 status TEXT NOT NULL CHECK(status IN ('queued','running','done','failed','cancelled')),
 created_at INTEGER NOT NULL, started_at INTEGER, finished_at INTEGER,
 result TEXT, error TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS admin_operations_active ON admin_operations(dedupe_key) WHERE status IN ('queued','running');
CREATE INDEX IF NOT EXISTS admin_operations_queue ON admin_operations(status,created_at);
