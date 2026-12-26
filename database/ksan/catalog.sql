-- KSAN.AI v37: complete fresh-install schema (14). No legacy migrations on application startup.

PRAGMA foreign_keys=ON;

CREATE TABLE IF NOT EXISTS meta (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY CHECK(id=1), schema_version INTEGER NOT NULL DEFAULT 14,
 instance_id TEXT NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
 indexed_revision INTEGER NOT NULL DEFAULT 0, demo INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS media_assets (
 moderation_status TEXT NOT NULL DEFAULT 'published' CHECK(moderation_status IN('published','pending','rejected')),
 enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN(0,1)),
 deleted_at TEXT,
 group_name TEXT NOT NULL DEFAULT 'other' CHECK(group_name IN('other','sellers','products','platforms')),
 id INTEGER PRIMARY KEY,
 uid TEXT NOT NULL UNIQUE CHECK(length(uid) BETWEEN 12 AND 100 AND instr(uid,'/')=0 AND instr(uid,char(92))=0 AND instr(uid,':')=0 AND instr(uid,'..')=0),
 mime TEXT NOT NULL CHECK(mime IN ('image/png','image/jpeg','image/webp')),
 bytes INTEGER NOT NULL CHECK(bytes>0), width INTEGER NOT NULL CHECK(width>0), height INTEGER NOT NULL CHECK(height>0),
 display_name TEXT NOT NULL DEFAULT '',
 sha256 TEXT NOT NULL, thumb_uid TEXT REFERENCES media_assets(uid), created_by_admin_id INTEGER,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)), created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS platforms (
 logo_enabled INTEGER NOT NULL DEFAULT 1 CHECK(logo_enabled IN(0,1)),
 creation_source TEXT NOT NULL DEFAULT 'feed' CHECK(creation_source IN ('admin','feed','legacy','demo','system')),
 created_by_admin_id INTEGER,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL,
 description TEXT NOT NULL DEFAULT '', priority_override INTEGER CHECK(priority_override BETWEEN 0 AND 100),
 sponsored INTEGER NOT NULL DEFAULT 0 CHECK(sponsored IN (0,1)),
 logo_uid TEXT REFERENCES media_assets(uid), status TEXT NOT NULL DEFAULT 'pending'
 CHECK(status IN ('published','pending','hidden')), created_at TEXT, updated_at TEXT
);

CREATE TABLE IF NOT EXISTS platform_aliases (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY, platform_id INTEGER NOT NULL REFERENCES platforms(id) ON DELETE CASCADE,
 alias TEXT NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS platform_endpoints (
 sort_position INTEGER CHECK(sort_position IS NULL OR (sort_position>=1 AND sort_position<=1000000)),
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 availability_status TEXT NOT NULL DEFAULT 'available' CHECK(availability_status IN ('available','offline')),
 id INTEGER PRIMARY KEY AUTOINCREMENT, platform_id INTEGER NOT NULL REFERENCES platforms(id) ON DELETE CASCADE,
 label TEXT NOT NULL, url TEXT NOT NULL, channel TEXT NOT NULL DEFAULT 'web',
 visibility TEXT NOT NULL DEFAULT 'public' CHECK(visibility IN ('public','parser')),
 parser_enabled INTEGER NOT NULL DEFAULT 0 CHECK(parser_enabled IN (0,1)),
 check_enabled INTEGER NOT NULL DEFAULT 1 CHECK(check_enabled IN (0,1)),
 parser_role TEXT NOT NULL DEFAULT 'entry' CHECK(parser_role IN ('entry','login','sellers','products','other')),
 build_seller INTEGER NOT NULL DEFAULT 0 CHECK(build_seller IN (0,1)),
 build_offer INTEGER NOT NULL DEFAULT 0 CHECK(build_offer IN (0,1)),
 show_platform INTEGER NOT NULL DEFAULT 1 CHECK(show_platform IN (0,1)),
 priority INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending'
 CHECK(status IN ('published','pending','hidden')), verified_at TEXT, created_at TEXT, updated_at TEXT
);

CREATE TABLE IF NOT EXISTS sellers (
 photo_enabled INTEGER NOT NULL DEFAULT 1 CHECK(photo_enabled IN(0,1)),
 creation_source TEXT NOT NULL DEFAULT 'feed' CHECK(creation_source IN ('admin','feed','legacy','demo','system')),
 created_by_admin_id INTEGER,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY AUTOINCREMENT, canonical_name TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'pending'
 CHECK(status IN ('published','pending','hidden')),
 preferred_platform_id INTEGER REFERENCES platforms(id),
 exclusive_platform_id INTEGER REFERENCES platforms(id),
 merge_locked INTEGER NOT NULL DEFAULT 0 CHECK(merge_locked IN (0,1)),
 merge_origin TEXT NOT NULL DEFAULT 'manual' CHECK(merge_origin IN ('manual','import','ai_confirmed','ai_inferred')),
 profile_card_id INTEGER REFERENCES seller_cards(id), photo_card_id INTEGER REFERENCES seller_cards(id),
 description_override TEXT, photo_uid_override TEXT REFERENCES media_assets(uid),
 created_at TEXT, updated_at TEXT
);

CREATE TABLE IF NOT EXISTS seller_cards (
 creation_source TEXT NOT NULL DEFAULT 'feed' CHECK(creation_source IN ('admin','feed','legacy','demo','system')),
 created_by_admin_id INTEGER,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY AUTOINCREMENT, seller_id INTEGER NOT NULL REFERENCES sellers(id),
 platform_id INTEGER NOT NULL REFERENCES platforms(id), external_id TEXT,
 name TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', categories_text TEXT NOT NULL DEFAULT '',
 seller_path TEXT, status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('published','pending','hidden')),
 identity_key TEXT, identity_verified INTEGER NOT NULL DEFAULT 0 CHECK(identity_verified IN (0,1)),
 priority_override INTEGER, recommendation_count INTEGER NOT NULL DEFAULT 0 CHECK(recommendation_count>=0), views INTEGER NOT NULL DEFAULT 0, legacy_source TEXT, legacy_id TEXT,
 created_at TEXT, updated_at TEXT, sales_count INTEGER CHECK(sales_count IS NULL OR (typeof(sales_count)='integer' AND sales_count>=0)), sales_checked_at TEXT,
 UNIQUE(platform_id,external_id), UNIQUE(legacy_source,legacy_id)
);

CREATE TABLE IF NOT EXISTS seller_platform_rules (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 seller_id INTEGER NOT NULL REFERENCES sellers(id) ON DELETE CASCADE,
 platform_id INTEGER NOT NULL REFERENCES platforms(id),
 enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN (0,1)),
 priority_override INTEGER, updated_at TEXT, PRIMARY KEY(seller_id,platform_id)
);

CREATE TABLE IF NOT EXISTS seller_contacts (
 sort_position INTEGER CHECK(sort_position IS NULL OR (sort_position>=1 AND sort_position<=1000000)),
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 availability_status TEXT NOT NULL DEFAULT 'available' CHECK(availability_status IN ('available','offline')),
 id INTEGER PRIMARY KEY AUTOINCREMENT, seller_id INTEGER NOT NULL REFERENCES sellers(id),
 card_id INTEGER REFERENCES seller_cards(id), platform_id INTEGER REFERENCES platforms(id),
 kind TEXT NOT NULL CHECK(kind IN ('web','telegram','email','phone','messenger','other')),
 label TEXT NOT NULL, value TEXT NOT NULL, priority INTEGER NOT NULL DEFAULT 0,
 status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('published','pending','hidden')),
 verified_at TEXT, created_at TEXT, updated_at TEXT
);

CREATE TABLE IF NOT EXISTS merge_suggestions (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY, card_a INTEGER NOT NULL REFERENCES seller_cards(id),
 card_b INTEGER NOT NULL REFERENCES seller_cards(id), score REAL NOT NULL,
 method TEXT NOT NULL, evidence_json TEXT NOT NULL DEFAULT '{}',
 status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','accepted','rejected')),
 created_at TEXT NOT NULL, updated_at TEXT, CHECK(card_a<card_b), UNIQUE(card_a,card_b)
);

CREATE TABLE IF NOT EXISTS merge_audit (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY, action TEXT NOT NULL, target_seller_id INTEGER,
 snapshot_json TEXT NOT NULL, actor TEXT NOT NULL, created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS products (
 creation_source TEXT NOT NULL DEFAULT 'feed' CHECK(creation_source IN ('admin','feed','legacy','demo','system')),
 created_by_admin_id INTEGER,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY AUTOINCREMENT, external_key TEXT UNIQUE, name TEXT NOT NULL,
 description TEXT NOT NULL DEFAULT '', category TEXT NOT NULL DEFAULT '',
 weight_grams REAL CHECK(weight_grams IS NULL OR weight_grams>=0),
 pack_quantity REAL CHECK(pack_quantity IS NULL OR pack_quantity>0), unit TEXT NOT NULL DEFAULT 'шт', unit_id INTEGER REFERENCES packaging_units(id),
 attributes_json TEXT NOT NULL DEFAULT '{}' CHECK(json_valid(attributes_json)),
 status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('published','pending','hidden')),
 created_at TEXT, updated_at TEXT
);

CREATE TABLE IF NOT EXISTS product_variants (
 creation_source TEXT NOT NULL DEFAULT 'feed' CHECK(creation_source IN ('admin','feed','legacy','demo','system')),
 created_by_admin_id INTEGER,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL REFERENCES products(id), sku TEXT,
 name TEXT NOT NULL, weight_grams REAL CHECK(weight_grams IS NULL OR weight_grams>=0),
 pack_quantity REAL CHECK(pack_quantity IS NULL OR pack_quantity>0), unit TEXT NOT NULL DEFAULT 'шт', unit_id INTEGER REFERENCES packaging_units(id),
 attributes_json TEXT NOT NULL DEFAULT '{}' CHECK(json_valid(attributes_json)),
 status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('published','pending','hidden')),
 created_at TEXT, updated_at TEXT, UNIQUE(product_id,sku)
);

CREATE TABLE IF NOT EXISTS offers (
 creation_source TEXT NOT NULL DEFAULT 'feed' CHECK(creation_source IN ('admin','feed','legacy','demo','system')),
 created_by_admin_id INTEGER,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY AUTOINCREMENT, card_id INTEGER NOT NULL REFERENCES seller_cards(id),
 product_id INTEGER NOT NULL REFERENCES products(id), variant_id INTEGER REFERENCES product_variants(id), external_id TEXT,
 title TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', offer_path TEXT,
 price_minor INTEGER CHECK(price_minor IS NULL OR typeof(price_minor)='integer' AND price_minor>=0), currency TEXT NOT NULL DEFAULT 'RUB',
 availability TEXT NOT NULL DEFAULT 'unknown' CHECK(availability IN ('in_stock','preorder','online','out_of_stock','unknown')),
 stock_quantity REAL CHECK(stock_quantity IS NULL OR stock_quantity>=0),
 min_quantity REAL NOT NULL DEFAULT 1 CHECK(min_quantity>0),
 pack_quantity REAL CHECK(pack_quantity IS NULL OR pack_quantity>0), unit TEXT NOT NULL DEFAULT 'шт', unit_id INTEGER REFERENCES packaging_units(id),
 weight_grams REAL CHECK(weight_grams IS NULL OR weight_grams>=0),
 attributes_json TEXT NOT NULL DEFAULT '{}' CHECK(json_valid(attributes_json)),
 status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('published','pending','hidden')),
 checked_at TEXT, created_at TEXT, updated_at TEXT, UNIQUE(card_id,external_id)
);

CREATE TABLE IF NOT EXISTS offer_links (
 sort_position INTEGER CHECK(sort_position IS NULL OR (sort_position>=1 AND sort_position<=1000000)),
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 availability_status TEXT NOT NULL DEFAULT 'available' CHECK(availability_status IN ('available','offline')),
 id INTEGER PRIMARY KEY AUTOINCREMENT, offer_id INTEGER NOT NULL REFERENCES offers(id) ON DELETE CASCADE,
 label TEXT NOT NULL, value TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'web',
 priority INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending'
 CHECK(status IN ('published','pending','hidden')), verified_at TEXT, created_at TEXT, updated_at TEXT
);

CREATE TABLE IF NOT EXISTS photos (
 parser_managed INTEGER NOT NULL DEFAULT 1 CHECK(parser_managed IN(0,1)),
 enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN(0,1)),
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY, card_id INTEGER REFERENCES seller_cards(id) ON DELETE CASCADE,
 product_id INTEGER REFERENCES products(id) ON DELETE CASCADE,
 offer_id INTEGER REFERENCES offers(id) ON DELETE CASCADE,
 position INTEGER NOT NULL CHECK(position BETWEEN 0 AND 4 OR (product_id IS NOT NULL AND position BETWEEN 5 AND 999)), photo_uid TEXT NOT NULL REFERENCES media_assets(uid), thumb_uid TEXT REFERENCES media_assets(uid),
 alt TEXT NOT NULL DEFAULT '', CHECK((card_id IS NOT NULL)+(product_id IS NOT NULL)+(offer_id IS NOT NULL)=1),
 UNIQUE(card_id,position), UNIQUE(product_id,position), UNIQUE(offer_id,position)
);

CREATE TABLE IF NOT EXISTS countries (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),code TEXT PRIMARY KEY, name TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS cities (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY, country_code TEXT REFERENCES countries(code), region TEXT NOT NULL DEFAULT '',
 name TEXT NOT NULL, latitude REAL, longitude REAL, UNIQUE(country_code,region,name),
 CHECK(latitude IS NULL OR latitude BETWEEN -90 AND 90), CHECK(longitude IS NULL OR longitude BETWEEN -180 AND 180)
);

CREATE TABLE IF NOT EXISTS city_aliases (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),id INTEGER PRIMARY KEY,city_id INTEGER NOT NULL REFERENCES cities(id),alias TEXT NOT NULL,UNIQUE(city_id,alias));

CREATE TABLE IF NOT EXISTS districts (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),id INTEGER PRIMARY KEY,city_id INTEGER NOT NULL REFERENCES cities(id),name TEXT NOT NULL,UNIQUE(city_id,name));

CREATE TABLE IF NOT EXISTS district_aliases (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),id INTEGER PRIMARY KEY,district_id INTEGER NOT NULL REFERENCES districts(id),alias TEXT NOT NULL,UNIQUE(district_id,alias));

CREATE TABLE IF NOT EXISTS platform_cities (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY, platform_id INTEGER NOT NULL REFERENCES platforms(id), external_id TEXT NOT NULL,
 name TEXT NOT NULL, city_id INTEGER REFERENCES cities(id), confirmed INTEGER NOT NULL DEFAULT 0 CHECK(confirmed IN (0,1)),
 UNIQUE(platform_id,external_id)
);

CREATE TABLE IF NOT EXISTS platform_districts (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY, platform_city_id INTEGER NOT NULL REFERENCES platform_cities(id), external_id TEXT NOT NULL,
 name TEXT NOT NULL, district_id INTEGER REFERENCES districts(id), confirmed INTEGER NOT NULL DEFAULT 0 CHECK(confirmed IN (0,1)),
 UNIQUE(platform_city_id,external_id)
);

CREATE TABLE IF NOT EXISTS offer_coverage (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY, offer_id INTEGER NOT NULL REFERENCES offers(id) ON DELETE CASCADE,
 scope TEXT NOT NULL CHECK(scope IN ('country','city','district','online')),
 country_code TEXT REFERENCES countries(code), platform_city_id INTEGER REFERENCES platform_cities(id),
 platform_district_id INTEGER REFERENCES platform_districts(id),
 allowed INTEGER NOT NULL DEFAULT 1 CHECK(allowed IN (0,1)),
 fulfillment TEXT NOT NULL DEFAULT 'delivery' CHECK(fulfillment IN ('pickup','delivery','online','unknown')),
 availability TEXT CHECK(availability IS NULL OR availability IN ('in_stock','preorder','online','out_of_stock','unknown')),
 stock_quantity REAL CHECK(stock_quantity IS NULL OR stock_quantity>=0),
 price_minor INTEGER CHECK(price_minor IS NULL OR typeof(price_minor)='integer' AND price_minor>=0), checked_at TEXT,
 CHECK((scope='country' AND country_code IS NOT NULL AND platform_city_id IS NULL AND platform_district_id IS NULL)
 OR (scope='city' AND platform_city_id IS NOT NULL AND platform_district_id IS NULL)
 OR (scope='district' AND platform_city_id IS NOT NULL AND platform_district_id IS NOT NULL)
 OR (scope='online' AND platform_city_id IS NULL AND platform_district_id IS NULL)),
 UNIQUE(offer_id,scope,country_code,platform_city_id,platform_district_id)
);

CREATE TABLE IF NOT EXISTS seller_reviews (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY, card_id INTEGER NOT NULL REFERENCES seller_cards(id) ON DELETE CASCADE,
 external_id TEXT, author TEXT NOT NULL DEFAULT '', rating INTEGER CHECK(rating IS NULL OR rating BETWEEN 1 AND 5),
 summary TEXT NOT NULL DEFAULT '', body TEXT NOT NULL DEFAULT '', positive TEXT NOT NULL DEFAULT '',negative TEXT NOT NULL DEFAULT '',
 recommended INTEGER CHECK(recommended IS NULL OR recommended IN (0,1)),
 status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('published','pending','hidden')),
 created_at TEXT, updated_at TEXT, imported_at TEXT, UNIQUE(card_id,external_id)
);

CREATE TABLE IF NOT EXISTS product_reviews (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL REFERENCES products(id), offer_id INTEGER REFERENCES offers(id),
 platform_id INTEGER REFERENCES platforms(id), external_id TEXT,
 author TEXT NOT NULL DEFAULT '', rating INTEGER CHECK(rating IS NULL OR rating BETWEEN 1 AND 5),
 summary TEXT NOT NULL DEFAULT '', body TEXT NOT NULL DEFAULT '',positive TEXT NOT NULL DEFAULT '',negative TEXT NOT NULL DEFAULT '',
 status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('published','pending','hidden')),
 created_at TEXT, updated_at TEXT, imported_at TEXT, UNIQUE(platform_id,external_id)
);

CREATE TABLE IF NOT EXISTS rating_stats (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 kind TEXT NOT NULL CHECK(kind IN ('card','product')), entity_id INTEGER NOT NULL,platform_id INTEGER NOT NULL DEFAULT 0,
 count INTEGER NOT NULL, mean REAL, recent_count INTEGER NOT NULL DEFAULT 0,recent_mean REAL,
 negative_count INTEGER NOT NULL DEFAULT 0, weighted_mean REAL, updated_at TEXT NOT NULL,
 PRIMARY KEY(kind,entity_id,platform_id)
);

CREATE TABLE IF NOT EXISTS search_aliases (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY, phrase TEXT NOT NULL UNIQUE, terms TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS search_documents (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 id INTEGER PRIMARY KEY, kind TEXT NOT NULL CHECK(kind IN ('card','offer','platform')),entity_id INTEGER NOT NULL,
 title TEXT NOT NULL, body TEXT NOT NULL, UNIQUE(kind,entity_id)
);

CREATE VIRTUAL TABLE IF NOT EXISTS search_fts USING fts5(title,body,content='search_documents',content_rowid='id',tokenize='unicode61',prefix='2 3 4');

CREATE TABLE IF NOT EXISTS dirty (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),kind TEXT NOT NULL,entity_id INTEGER NOT NULL,PRIMARY KEY(kind,entity_id));

CREATE TABLE IF NOT EXISTS imports (
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),source_key TEXT PRIMARY KEY, fingerprint TEXT NOT NULL,created_at TEXT NOT NULL);

CREATE TABLE IF NOT EXISTS promotion_rules (
 id INTEGER PRIMARY KEY, name TEXT NOT NULL,
 target_type TEXT NOT NULL CHECK(target_type IN ('platform','seller','product','offer')),
 target_id INTEGER NOT NULL CHECK(target_id>0), platform_id INTEGER REFERENCES platforms(id),
 audience TEXT NOT NULL DEFAULT 'all' CHECK(audience IN ('all','guest','authenticated','user')),
 audience_user_id TEXT, query_terms TEXT NOT NULL DEFAULT '', category TEXT NOT NULL DEFAULT '',
 weight INTEGER NOT NULL DEFAULT 20 CHECK(weight BETWEEN 0 AND 100),
 sponsored INTEGER NOT NULL DEFAULT 1 CHECK(sponsored IN (0,1)),
 enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN (0,1)),
 starts_at TEXT, ends_at TEXT, created_by_admin_id INTEGER, created_at TEXT, updated_at TEXT,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 CHECK(audience!='user' OR length(trim(audience_user_id))>0),
 CHECK(ends_at IS NULL OR starts_at IS NULL OR ends_at>starts_at)
);

CREATE TABLE IF NOT EXISTS packaging_units (
 id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL,
 symbol TEXT NOT NULL, dimension TEXT NOT NULL CHECK(dimension IN ('count','mass','volume','length','other')),
 base_multiplier REAL NOT NULL DEFAULT 1 CHECK(base_multiplier>0),
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 created_at TEXT, updated_at TEXT
);

CREATE TABLE IF NOT EXISTS categories (
 id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES categories(id) ON DELETE RESTRICT,
 code TEXT NOT NULL UNIQUE, name TEXT NOT NULL, description TEXT NOT NULL DEFAULT '',
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)), created_at TEXT, updated_at TEXT
);

CREATE TABLE IF NOT EXISTS platform_categories (
 id INTEGER PRIMARY KEY, platform_id INTEGER NOT NULL REFERENCES platforms(id) ON DELETE RESTRICT,
 parent_id INTEGER REFERENCES platform_categories(id) ON DELETE RESTRICT,
 external_id TEXT NOT NULL, name TEXT NOT NULL,
 category_id INTEGER REFERENCES categories(id) ON DELETE RESTRICT,
 confirmed INTEGER NOT NULL DEFAULT 0 CHECK(confirmed IN(0,1)),
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)), external_category_id TEXT, external_subcategory_id TEXT,
 UNIQUE(platform_id,external_id)
);

CREATE TABLE IF NOT EXISTS product_categories (
 product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE,
 category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE RESTRICT,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN(0,1)), PRIMARY KEY(product_id,category_id)
);

CREATE TABLE IF NOT EXISTS seller_card_categories (
 card_id INTEGER NOT NULL REFERENCES seller_cards(id) ON DELETE CASCADE,
 category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE RESTRICT,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN(0,1)), PRIMARY KEY(card_id,category_id)
);

CREATE TABLE IF NOT EXISTS offer_categories (
 offer_id INTEGER NOT NULL REFERENCES offers(id) ON DELETE CASCADE,
 category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE RESTRICT,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN(0,1)), PRIMARY KEY(offer_id,category_id)
);

CREATE TABLE IF NOT EXISTS offer_platform_categories (
 offer_id INTEGER NOT NULL REFERENCES offers(id) ON DELETE CASCADE,
 platform_category_id INTEGER NOT NULL REFERENCES platform_categories(id) ON DELETE RESTRICT,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN(0,1)), PRIMARY KEY(offer_id,platform_category_id)
);

CREATE TABLE IF NOT EXISTS platform_photos (
 enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN(0,1)),
 id INTEGER PRIMARY KEY, platform_id INTEGER NOT NULL REFERENCES platforms(id) ON DELETE CASCADE,
 photo_uid TEXT NOT NULL REFERENCES media_assets(uid), position INTEGER NOT NULL CHECK(position BETWEEN 0 AND 4),
 alt TEXT NOT NULL DEFAULT '', is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN(0,1)),
 UNIQUE(platform_id,position)
);

CREATE TABLE IF NOT EXISTS parser_platform_settings (
 platform_id INTEGER PRIMARY KEY REFERENCES platforms(id) ON DELETE CASCADE,
 module TEXT NOT NULL DEFAULT '', enabled INTEGER NOT NULL DEFAULT 0 CHECK(enabled IN (0,1)),
 proxy TEXT NOT NULL DEFAULT '', proxy_enabled INTEGER NOT NULL DEFAULT 1 CHECK(proxy_enabled IN (0,1)), login_json TEXT NOT NULL DEFAULT '{}',
 revision INTEGER NOT NULL DEFAULT 1, updated_at TEXT NOT NULL,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1))
, collection_json TEXT NOT NULL DEFAULT '{}' CHECK(json_valid(collection_json)));

CREATE TABLE IF NOT EXISTS parser_accounts (
 id INTEGER PRIMARY KEY AUTOINCREMENT, platform_id INTEGER NOT NULL REFERENCES platforms(id) ON DELETE CASCADE,
 login_hash TEXT NOT NULL, login_encrypted TEXT NOT NULL, password_encrypted TEXT NOT NULL,
 enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN (0,1)), credential_version INTEGER NOT NULL DEFAULT 1,
 authentication TEXT NOT NULL DEFAULT 'unknown' CHECK(authentication IN ('unknown','authenticated','rejected','manual_required')),
 last_auth_at INTEGER, last_error_code TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN (0,1)),
 UNIQUE(platform_id,login_hash)
);

CREATE TABLE IF NOT EXISTS platform_endpoint_health (
 endpoint_id INTEGER PRIMARY KEY REFERENCES platform_endpoints(id) ON DELETE CASCADE,
 origin TEXT NOT NULL, fingerprint TEXT NOT NULL,
 status TEXT NOT NULL CHECK(status IN ('unknown','available','protected','offline')),
 checked_at INTEGER NOT NULL DEFAULT 0, available_at INTEGER,
 valid_until INTEGER NOT NULL DEFAULT 0, retry_after INTEGER NOT NULL DEFAULT 0,
 http_code INTEGER, latency_ms INTEGER NOT NULL DEFAULT 0,
 reason TEXT NOT NULL DEFAULT '', failures INTEGER NOT NULL DEFAULT 0,
 requested_at INTEGER NOT NULL DEFAULT 0,
 unavailable_since INTEGER, dead_at INTEGER, proxy_port INTEGER,
 probe_attempts INTEGER NOT NULL DEFAULT 0, check_url TEXT NOT NULL DEFAULT '',
 routes_json TEXT NOT NULL DEFAULT '{}'
);

CREATE TABLE IF NOT EXISTS platform_packaging_units (
 id INTEGER PRIMARY KEY, platform_id INTEGER NOT NULL REFERENCES platforms(id),
 external_id TEXT NOT NULL, name TEXT NOT NULL, symbol TEXT NOT NULL,
 dimension TEXT NOT NULL DEFAULT 'other' CHECK(dimension IN('count','mass','volume','length','other')),
 base_multiplier REAL NOT NULL DEFAULT 1 CHECK(base_multiplier>0),
 unit_id INTEGER REFERENCES packaging_units(id), confirmed INTEGER NOT NULL DEFAULT 0 CHECK(confirmed IN(0,1)),
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN(0,1)), UNIQUE(platform_id,external_id)
);

CREATE TABLE IF NOT EXISTS seller_name_lookup (
 card_id INTEGER NOT NULL REFERENCES seller_cards(id) ON DELETE CASCADE,
 source TEXT NOT NULL CHECK(source IN('card','seller')),
 name_key TEXT NOT NULL,
 PRIMARY KEY(card_id,source)
);

CREATE TABLE IF NOT EXISTS parser_sync_runs (
 id INTEGER PRIMARY KEY, platform_id INTEGER NOT NULL REFERENCES platforms(id) ON DELETE CASCADE,
 mode TEXT NOT NULL CHECK(mode IN('full','cities','districts','categories','delivery','sellers','descriptions','accounts','products')), status TEXT NOT NULL CHECK(status IN('queued','running','done','failed','cancelled')),
 created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, requested_workers INTEGER NOT NULL DEFAULT 5
);

CREATE TABLE IF NOT EXISTS parser_sync_tasks (
 id INTEGER PRIMARY KEY, run_id INTEGER NOT NULL REFERENCES parser_sync_runs(id) ON DELETE CASCADE,
 kind TEXT NOT NULL CHECK(kind IN('cities','districts','categories','delivery','sellers','descriptions','accounts','product_store','product_page','product_detail','product_stock','product_commit')), target TEXT NOT NULL,
 status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN('pending','running','done','failed','cancelled')),
 owner TEXT, lease_until INTEGER, attempts INTEGER NOT NULL DEFAULT 0,
 fingerprint TEXT, error_code TEXT, updated_at INTEGER NOT NULL,
 UNIQUE(run_id,kind,target)
);

CREATE TABLE IF NOT EXISTS inventory_scans (
 id INTEGER PRIMARY KEY, run_id INTEGER NOT NULL REFERENCES parser_sync_runs(id) ON DELETE CASCADE,
 platform_id INTEGER NOT NULL REFERENCES platforms(id), card_id INTEGER NOT NULL REFERENCES seller_cards(id),
 store_external_id TEXT NOT NULL,
 status TEXT NOT NULL DEFAULT 'staging' CHECK(status IN('staging','committed','failed','cancelled')),
 store_missing INTEGER NOT NULL DEFAULT 0 CHECK(store_missing IN(0,1)),
 error_code TEXT, started_at TEXT NOT NULL, completed_at TEXT, summary_json TEXT NOT NULL DEFAULT '{}',
 UNIQUE(run_id,card_id)
);

CREATE TABLE IF NOT EXISTS inventory_scan_tasks (
 task_id INTEGER PRIMARY KEY REFERENCES parser_sync_tasks(id) ON DELETE CASCADE,
 scan_id INTEGER NOT NULL REFERENCES inventory_scans(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS platform_products (
 id INTEGER PRIMARY KEY, platform_id INTEGER NOT NULL REFERENCES platforms(id),
 card_id INTEGER NOT NULL REFERENCES seller_cards(id), external_id TEXT NOT NULL,
 product_id INTEGER NOT NULL REFERENCES products(id), initialized INTEGER NOT NULL DEFAULT 0,
 availability TEXT NOT NULL DEFAULT 'unknown' CHECK(availability IN('unknown','in_stock','out_of_stock')),
 last_scan_id INTEGER REFERENCES inventory_scans(id), checked_at TEXT,
 UNIQUE(platform_id,external_id), UNIQUE(card_id,external_id), UNIQUE(product_id)
);

CREATE TABLE IF NOT EXISTS platform_product_categories (
 platform_product_id INTEGER NOT NULL REFERENCES platform_products(id) ON DELETE CASCADE,
 platform_category_id INTEGER NOT NULL REFERENCES platform_categories(id),
 PRIMARY KEY(platform_product_id,platform_category_id)
);

CREATE TABLE IF NOT EXISTS inventory_pages (
 id INTEGER PRIMARY KEY, scan_id INTEGER NOT NULL REFERENCES inventory_scans(id) ON DELETE CASCADE,
 category_id TEXT NOT NULL, subcategory_id TEXT NOT NULL, page INTEGER NOT NULL CHECK(page BETWEEN 1 AND 10000),
 fingerprint TEXT, UNIQUE(scan_id,category_id,subcategory_id,page)
);

CREATE TABLE IF NOT EXISTS inventory_products (
 id INTEGER PRIMARY KEY, scan_id INTEGER NOT NULL REFERENCES inventory_scans(id) ON DELETE CASCADE,
 source_id INTEGER NOT NULL REFERENCES platform_products(id), external_id TEXT NOT NULL,
 detail_json TEXT, thumbnail_path TEXT NOT NULL DEFAULT '',
 UNIQUE(scan_id,external_id)
);

CREATE TABLE IF NOT EXISTS inventory_product_categories (
 scan_product_id INTEGER NOT NULL REFERENCES inventory_products(id) ON DELETE CASCADE,
 platform_category_id INTEGER NOT NULL REFERENCES platform_categories(id),
 PRIMARY KEY(scan_product_id,platform_category_id)
);

CREATE TABLE IF NOT EXISTS inventory_stock_pages (
 id INTEGER PRIMARY KEY, scan_product_id INTEGER NOT NULL REFERENCES inventory_products(id) ON DELETE CASCADE,
 city_external_id TEXT NOT NULL, rows_json TEXT, checked_at TEXT,
 UNIQUE(scan_product_id,city_external_id)
);

CREATE TABLE IF NOT EXISTS inventory_positions (
 offer_id INTEGER PRIMARY KEY REFERENCES offers(id) ON DELETE CASCADE,
 source_id INTEGER NOT NULL REFERENCES platform_products(id), identity_key TEXT NOT NULL,
 platform_city_id INTEGER NOT NULL REFERENCES platform_cities(id),
 platform_district_id INTEGER REFERENCES platform_districts(id),
 platform_unit_id INTEGER NOT NULL REFERENCES platform_packaging_units(id),
 quantity_text TEXT NOT NULL, note TEXT NOT NULL DEFAULT '', fulfillment_label TEXT NOT NULL,
 last_seen_scan_id INTEGER REFERENCES inventory_scans(id), platform_delivery_type_id INTEGER REFERENCES platform_delivery_types(id), note_override TEXT, UNIQUE(source_id,identity_key)
);

CREATE TABLE IF NOT EXISTS inventory_history (
 scan_id INTEGER NOT NULL REFERENCES inventory_scans(id), offer_id INTEGER NOT NULL REFERENCES offers(id),
 available INTEGER NOT NULL CHECK(available IN(0,1)), price_minor INTEGER, currency TEXT NOT NULL,
 quantity_text TEXT NOT NULL, platform_unit_id INTEGER NOT NULL REFERENCES platform_packaging_units(id),
 note TEXT NOT NULL DEFAULT '', checked_at TEXT NOT NULL,
 PRIMARY KEY(scan_id,offer_id)
);

CREATE TABLE IF NOT EXISTS inventory_image_sources (
 source_id INTEGER NOT NULL REFERENCES platform_products(id), source_key TEXT NOT NULL,
 photo_id INTEGER REFERENCES photos(id) ON DELETE SET NULL,
 PRIMARY KEY(source_id,source_key)
);

CREATE TABLE IF NOT EXISTS inventory_sync_scope (
 run_id INTEGER PRIMARY KEY REFERENCES parser_sync_runs(id) ON DELETE CASCADE,
 store_external_id TEXT
);

CREATE TABLE IF NOT EXISTS platform_delivery_types (
 id INTEGER PRIMARY KEY, platform_id INTEGER NOT NULL REFERENCES platforms(id) ON DELETE CASCADE,
 external_id TEXT NOT NULL, name TEXT NOT NULL, source_name TEXT NOT NULL DEFAULT '',
 fulfillment TEXT CHECK(fulfillment IS NULL OR fulfillment IN('pickup','delivery','online')),
 enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN(0,1)),
 is_edit_locked INTEGER NOT NULL DEFAULT 0 CHECK(is_edit_locked IN(0,1)),
 checked_at TEXT, UNIQUE(platform_id,external_id)
);

CREATE INDEX IF NOT EXISTS endpoint_platform ON platform_endpoints(platform_id,status,priority DESC);

CREATE INDEX IF NOT EXISTS card_seller ON seller_cards(seller_id,platform_id,status);

CREATE INDEX IF NOT EXISTS card_platform ON seller_cards(platform_id,status,id);

CREATE INDEX IF NOT EXISTS contact_seller ON seller_contacts(seller_id,status,priority DESC);

CREATE INDEX IF NOT EXISTS variant_product ON product_variants(product_id,status,weight_grams);

CREATE INDEX IF NOT EXISTS offer_card_product ON offers(card_id,product_id,status);

CREATE INDEX IF NOT EXISTS offer_product ON offers(product_id,status,card_id);

CREATE INDEX IF NOT EXISTS platform_city_canonical ON platform_cities(city_id,confirmed,platform_id);

CREATE INDEX IF NOT EXISTS coverage_offer ON offer_coverage(offer_id,scope,allowed);

CREATE INDEX IF NOT EXISTS coverage_city ON offer_coverage(platform_city_id,allowed,offer_id);

CREATE INDEX IF NOT EXISTS coverage_district ON offer_coverage(platform_district_id,allowed,offer_id);

CREATE INDEX IF NOT EXISTS seller_review_card ON seller_reviews(card_id,status,created_at DESC);

CREATE INDEX IF NOT EXISTS product_review_product ON product_reviews(product_id,platform_id,status,created_at DESC);

CREATE INDEX IF NOT EXISTS promotion_active ON promotion_rules(enabled,audience,target_type,target_id);

CREATE INDEX IF NOT EXISTS categories_parent ON categories(parent_id,name,id);

CREATE INDEX IF NOT EXISTS platform_categories_owner ON platform_categories(platform_id,parent_id,name);

CREATE INDEX IF NOT EXISTS platform_categories_mapped ON platform_categories(category_id,confirmed);

CREATE INDEX IF NOT EXISTS product_category_reverse ON product_categories(category_id,product_id);

CREATE INDEX IF NOT EXISTS offer_category_reverse ON offer_categories(category_id,offer_id);

CREATE INDEX IF NOT EXISTS card_category_reverse ON seller_card_categories(category_id,card_id);

CREATE INDEX IF NOT EXISTS city_country_names ON cities(country_code,name,id);

CREATE INDEX IF NOT EXISTS district_city_names ON districts(city_id,name,id);

CREATE INDEX IF NOT EXISTS platform_cities_names ON platform_cities(platform_id,name,id);

CREATE INDEX IF NOT EXISTS platform_districts_names ON platform_districts(platform_city_id,name,id);

CREATE UNIQUE INDEX IF NOT EXISTS packaging_units_symbol ON packaging_units(symbol);

CREATE INDEX IF NOT EXISTS parser_accounts_platform ON parser_accounts(platform_id,id);

CREATE INDEX IF NOT EXISTS endpoint_health_due ON platform_endpoint_health(retry_after,valid_until,requested_at);

CREATE INDEX IF NOT EXISTS platform_units_owner ON platform_packaging_units(platform_id,name,id);

CREATE INDEX IF NOT EXISTS photos_asset ON photos(photo_uid);

CREATE INDEX IF NOT EXISTS photos_thumb ON photos(thumb_uid);

CREATE INDEX IF NOT EXISTS platform_photos_asset ON platform_photos(photo_uid);

CREATE INDEX IF NOT EXISTS platform_logo_asset ON platforms(logo_uid);

CREATE INDEX IF NOT EXISTS seller_name_lookup_key ON seller_name_lookup(name_key,card_id);

CREATE UNIQUE INDEX IF NOT EXISTS parser_one_active_sync ON parser_sync_runs(platform_id) WHERE status IN('queued','running');

CREATE INDEX IF NOT EXISTS parser_sync_ready ON parser_sync_tasks(run_id,status,lease_until,id);

CREATE UNIQUE INDEX IF NOT EXISTS parser_sync_page_fingerprint ON parser_sync_tasks(run_id,kind,fingerprint) WHERE fingerprint IS NOT NULL;

CREATE INDEX IF NOT EXISTS inventory_scan_card ON inventory_scans(card_id,id DESC);

CREATE INDEX IF NOT EXISTS inventory_scan_pending ON inventory_scans(run_id,status,id);

CREATE INDEX IF NOT EXISTS inventory_tasks_scan ON inventory_scan_tasks(scan_id,task_id);

CREATE UNIQUE INDEX IF NOT EXISTS inventory_page_repeat ON inventory_pages(scan_id,category_id,subcategory_id,fingerprint) WHERE fingerprint IS NOT NULL;

CREATE INDEX IF NOT EXISTS inventory_position_city ON inventory_positions(platform_city_id,platform_district_id,source_id);

CREATE INDEX IF NOT EXISTS platform_parser_domains ON platform_endpoints(platform_id,parser_enabled,url);

CREATE INDEX IF NOT EXISTS endpoint_monitor_enabled ON platform_endpoints(check_enabled,id);

CREATE INDEX IF NOT EXISTS media_group_state ON media_assets(group_name,enabled,deleted_at,id);

CREATE INDEX IF NOT EXISTS seller_photo_asset ON sellers(photo_uid_override);

CREATE INDEX IF NOT EXISTS delivery_names ON platform_delivery_types(platform_id,name);

CREATE INDEX IF NOT EXISTS source_products_card ON platform_products(card_id,availability,id);

CREATE INDEX IF NOT EXISTS source_products_platform ON platform_products(platform_id,availability,id);

CREATE INDEX IF NOT EXISTS source_city_names ON platform_cities(platform_id,name,id);

CREATE INDEX IF NOT EXISTS source_district_names ON platform_districts(platform_city_id,name,id);

CREATE INDEX IF NOT EXISTS inventory_history_offer ON inventory_history(offer_id,scan_id DESC);

CREATE INDEX IF NOT EXISTS inventory_stock_product ON inventory_stock_pages(scan_product_id,id);

CREATE INDEX IF NOT EXISTS parser_tasks_status ON parser_sync_tasks(status,updated_at,id);

CREATE INDEX IF NOT EXISTS inventory_delivery ON inventory_positions(platform_delivery_type_id,offer_id);

CREATE VIEW IF NOT EXISTS visible_cards AS
 SELECT c.*,s.canonical_name,s.preferred_platform_id,s.exclusive_platform_id,p.code AS platform_code,p.name AS platform_name,
 CASE WHEN p.logo_enabled=1 THEN p.logo_uid ELSE NULL END AS logo_uid,p.priority_override AS platform_priority,p.sponsored AS platform_sponsored,COALESCE(r.priority_override,c.priority_override) AS manual_priority
 FROM seller_cards c JOIN sellers s ON s.id=c.seller_id JOIN platforms p ON p.id=c.platform_id
 LEFT JOIN seller_platform_rules r ON r.seller_id=s.id AND r.platform_id=p.id
 WHERE c.status='published' AND s.status='published' AND p.status='published'
 AND COALESCE(r.enabled,1)=1 AND (s.exclusive_platform_id IS NULL OR s.exclusive_platform_id=p.id);

CREATE VIEW IF NOT EXISTS visible_offers AS
 SELECT o.*,c.seller_id,c.platform_id,c.platform_code,c.platform_name,c.name AS card_name,c.canonical_name,
 c.preferred_platform_id,c.manual_priority,c.logo_uid,c.platform_priority,c.platform_sponsored,
 p.name AS model_name,p.category,p.attributes_json AS model_attributes_json,
 COALESCE(pv.weight_grams,p.weight_grams) AS model_weight_grams,COALESCE(pv.pack_quantity,p.pack_quantity) AS model_pack_quantity,
 pv.name AS variant_name,pv.weight_grams AS variant_weight_grams,pv.pack_quantity AS variant_pack_quantity,pv.unit AS variant_unit,pv.attributes_json AS variant_attributes_json
 FROM offers o JOIN visible_cards c ON c.id=o.card_id JOIN products p ON p.id=o.product_id
 LEFT JOIN product_variants pv ON pv.id=o.variant_id AND pv.product_id=o.product_id
 WHERE o.status='published' AND p.status='published' AND (o.variant_id IS NULL OR pv.status='published') AND (NOT EXISTS(SELECT 1 FROM inventory_positions ip WHERE ip.offer_id=o.id) OR o.availability='in_stock') AND NOT EXISTS(SELECT 1 FROM inventory_positions delivery_enabled_guard JOIN platform_delivery_types delivery ON delivery.id=delivery_enabled_guard.platform_delivery_type_id WHERE delivery_enabled_guard.offer_id=o.id AND delivery.enabled=0);

CREATE TRIGGER IF NOT EXISTS docs_ai AFTER INSERT ON search_documents BEGIN
 INSERT INTO search_fts(rowid,title,body) VALUES(new.id,new.title,new.body); END;

CREATE TRIGGER IF NOT EXISTS docs_ad AFTER DELETE ON search_documents BEGIN
 INSERT INTO search_fts(search_fts,rowid,title,body) VALUES('delete',old.id,old.title,old.body); END;

CREATE TRIGGER IF NOT EXISTS docs_au AFTER UPDATE ON search_documents BEGIN
 INSERT INTO search_fts(search_fts,rowid,title,body) VALUES('delete',old.id,old.title,old.body);
 INSERT INTO search_fts(rowid,title,body) VALUES(new.id,new.title,new.body); END;

CREATE TRIGGER IF NOT EXISTS check_seller_contacts_insert BEFORE INSERT ON seller_contacts WHEN (new.card_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM seller_cards c WHERE c.id=new.card_id AND c.seller_id=new.seller_id AND (new.platform_id IS NULL OR c.platform_id=new.platform_id))) BEGIN SELECT RAISE(ABORT,'KSAN: inconsistent relation in seller_contacts'); END;

CREATE TRIGGER IF NOT EXISTS check_seller_contacts_update BEFORE UPDATE ON seller_contacts WHEN (new.card_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM seller_cards c WHERE c.id=new.card_id AND c.seller_id=new.seller_id AND (new.platform_id IS NULL OR c.platform_id=new.platform_id))) BEGIN SELECT RAISE(ABORT,'KSAN: inconsistent relation in seller_contacts'); END;

CREATE TRIGGER IF NOT EXISTS check_platform_districts_insert BEFORE INSERT ON platform_districts WHEN (new.district_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM districts d JOIN platform_cities pc ON pc.id=new.platform_city_id WHERE d.id=new.district_id AND d.city_id=pc.city_id)) BEGIN SELECT RAISE(ABORT,'KSAN: inconsistent relation in platform_districts'); END;

CREATE TRIGGER IF NOT EXISTS check_platform_districts_update BEFORE UPDATE ON platform_districts WHEN (new.district_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM districts d JOIN platform_cities pc ON pc.id=new.platform_city_id WHERE d.id=new.district_id AND d.city_id=pc.city_id)) BEGIN SELECT RAISE(ABORT,'KSAN: inconsistent relation in platform_districts'); END;

CREATE TRIGGER IF NOT EXISTS check_offer_coverage_insert BEFORE INSERT ON offer_coverage WHEN (new.platform_city_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM offers o JOIN seller_cards c ON c.id=o.card_id JOIN platform_cities pc ON pc.id=new.platform_city_id WHERE o.id=new.offer_id AND c.platform_id=pc.platform_id)) OR (new.platform_district_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM platform_districts pd WHERE pd.id=new.platform_district_id AND pd.platform_city_id=new.platform_city_id)) BEGIN SELECT RAISE(ABORT,'KSAN: inconsistent relation in offer_coverage'); END;

CREATE TRIGGER IF NOT EXISTS check_offer_coverage_update BEFORE UPDATE ON offer_coverage WHEN (new.platform_city_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM offers o JOIN seller_cards c ON c.id=o.card_id JOIN platform_cities pc ON pc.id=new.platform_city_id WHERE o.id=new.offer_id AND c.platform_id=pc.platform_id)) OR (new.platform_district_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM platform_districts pd WHERE pd.id=new.platform_district_id AND pd.platform_city_id=new.platform_city_id)) BEGIN SELECT RAISE(ABORT,'KSAN: inconsistent relation in offer_coverage'); END;

CREATE TRIGGER IF NOT EXISTS check_product_reviews_insert BEFORE INSERT ON product_reviews WHEN (new.offer_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM offers o JOIN seller_cards c ON c.id=o.card_id WHERE o.id=new.offer_id AND o.product_id=new.product_id AND (new.platform_id IS NULL OR c.platform_id=new.platform_id))) BEGIN SELECT RAISE(ABORT,'KSAN: inconsistent relation in product_reviews'); END;

CREATE TRIGGER IF NOT EXISTS check_product_reviews_update BEFORE UPDATE ON product_reviews WHEN (new.offer_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM offers o JOIN seller_cards c ON c.id=o.card_id WHERE o.id=new.offer_id AND o.product_id=new.product_id AND (new.platform_id IS NULL OR c.platform_id=new.platform_id))) BEGIN SELECT RAISE(ABORT,'KSAN: inconsistent relation in product_reviews'); END;

CREATE TRIGGER IF NOT EXISTS rev_platforms_insert AFTER INSERT ON platforms BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('platform',new.id); END;

CREATE TRIGGER IF NOT EXISTS rev_platforms_update AFTER UPDATE ON platforms BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('platform',new.id); END;

CREATE TRIGGER IF NOT EXISTS rev_platforms_delete AFTER DELETE ON platforms BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('platform',old.id); END;

CREATE TRIGGER IF NOT EXISTS rev_platform_aliases_insert AFTER INSERT ON platform_aliases BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_platform_aliases_update AFTER UPDATE ON platform_aliases BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_platform_aliases_delete AFTER DELETE ON platform_aliases BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_platform_endpoints_insert AFTER INSERT ON platform_endpoints BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_platform_endpoints_update AFTER UPDATE ON platform_endpoints BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_platform_endpoints_delete AFTER DELETE ON platform_endpoints BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_sellers_insert AFTER INSERT ON sellers BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_sellers_update AFTER UPDATE ON sellers BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_sellers_delete AFTER DELETE ON sellers BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_seller_cards_insert AFTER INSERT ON seller_cards BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('card',new.id); INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers WHERE card_id=new.id; END;

CREATE TRIGGER IF NOT EXISTS rev_seller_cards_update AFTER UPDATE ON seller_cards BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('card',new.id); INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers WHERE card_id=new.id; END;

CREATE TRIGGER IF NOT EXISTS rev_seller_cards_delete AFTER DELETE ON seller_cards BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('card',old.id); INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers WHERE card_id=old.id; END;

CREATE TRIGGER IF NOT EXISTS rev_seller_platform_rules_insert AFTER INSERT ON seller_platform_rules BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_seller_platform_rules_update AFTER UPDATE ON seller_platform_rules BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_seller_platform_rules_delete AFTER DELETE ON seller_platform_rules BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_seller_contacts_insert AFTER INSERT ON seller_contacts BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_seller_contacts_update AFTER UPDATE ON seller_contacts BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_seller_contacts_delete AFTER DELETE ON seller_contacts BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_products_insert AFTER INSERT ON products BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers WHERE product_id=new.id; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('product_stats',new.id); END;

CREATE TRIGGER IF NOT EXISTS rev_products_update AFTER UPDATE ON products BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers WHERE product_id=new.id; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('product_stats',new.id); END;

CREATE TRIGGER IF NOT EXISTS rev_products_delete AFTER DELETE ON products BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers WHERE product_id=old.id; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('product_stats',old.id); END;

CREATE TRIGGER IF NOT EXISTS rev_offers_insert AFTER INSERT ON offers BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('offer',new.id); END;

CREATE TRIGGER IF NOT EXISTS rev_offers_update AFTER UPDATE ON offers BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('offer',new.id); END;

CREATE TRIGGER IF NOT EXISTS rev_offers_delete AFTER DELETE ON offers BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('offer',old.id); END;

CREATE TRIGGER IF NOT EXISTS rev_offer_links_insert AFTER INSERT ON offer_links BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_offer_links_update AFTER UPDATE ON offer_links BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_offer_links_delete AFTER DELETE ON offer_links BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_photos_insert AFTER INSERT ON photos BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_photos_update AFTER UPDATE ON photos BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_photos_delete AFTER DELETE ON photos BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_countries_insert AFTER INSERT ON countries BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_countries_update AFTER UPDATE ON countries BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_countries_delete AFTER DELETE ON countries BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_cities_insert AFTER INSERT ON cities BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_cities_update AFTER UPDATE ON cities BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_cities_delete AFTER DELETE ON cities BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_city_aliases_insert AFTER INSERT ON city_aliases BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_city_aliases_update AFTER UPDATE ON city_aliases BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_city_aliases_delete AFTER DELETE ON city_aliases BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_districts_insert AFTER INSERT ON districts BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_districts_update AFTER UPDATE ON districts BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_districts_delete AFTER DELETE ON districts BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_district_aliases_insert AFTER INSERT ON district_aliases BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_district_aliases_update AFTER UPDATE ON district_aliases BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_district_aliases_delete AFTER DELETE ON district_aliases BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_platform_cities_insert AFTER INSERT ON platform_cities BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_platform_cities_update AFTER UPDATE ON platform_cities BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_platform_cities_delete AFTER DELETE ON platform_cities BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_platform_districts_insert AFTER INSERT ON platform_districts BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_platform_districts_update AFTER UPDATE ON platform_districts BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_platform_districts_delete AFTER DELETE ON platform_districts BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_offer_coverage_insert AFTER INSERT ON offer_coverage BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_offer_coverage_update AFTER UPDATE ON offer_coverage BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_offer_coverage_delete AFTER DELETE ON offer_coverage BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_seller_reviews_insert AFTER INSERT ON seller_reviews BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('card_stats',new.card_id); END;

CREATE TRIGGER IF NOT EXISTS rev_seller_reviews_update AFTER UPDATE ON seller_reviews BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('card_stats',new.card_id); END;

CREATE TRIGGER IF NOT EXISTS rev_seller_reviews_delete AFTER DELETE ON seller_reviews BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('card_stats',old.card_id); END;

CREATE TRIGGER IF NOT EXISTS rev_product_reviews_insert AFTER INSERT ON product_reviews BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('product_stats',new.product_id); END;

CREATE TRIGGER IF NOT EXISTS rev_product_reviews_update AFTER UPDATE ON product_reviews BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('product_stats',new.product_id); END;

CREATE TRIGGER IF NOT EXISTS rev_product_reviews_delete AFTER DELETE ON product_reviews BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('product_stats',old.product_id); END;

CREATE TRIGGER IF NOT EXISTS rev_search_aliases_insert AFTER INSERT ON search_aliases BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_search_aliases_update AFTER UPDATE ON search_aliases BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS rev_search_aliases_delete AFTER DELETE ON search_aliases BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS guard_city_remap BEFORE UPDATE OF city_id,platform_id ON platform_cities
WHEN EXISTS(SELECT 1 FROM platform_districts pd JOIN districts d ON d.id=pd.district_id WHERE pd.platform_city_id=old.id AND (new.city_id IS NULL OR d.city_id<>new.city_id))
 OR (new.platform_id<>old.platform_id AND EXISTS(SELECT 1 FROM offer_coverage WHERE platform_city_id=old.id))
BEGIN SELECT RAISE(ABORT,'KSAN: detach district/coverage before remapping city'); END;

CREATE TRIGGER IF NOT EXISTS guard_district_city BEFORE UPDATE OF city_id ON districts
WHEN new.city_id<>old.city_id AND EXISTS(SELECT 1 FROM platform_districts WHERE district_id=old.id)
BEGIN SELECT RAISE(ABORT,'KSAN: detach mapped district before changing its city'); END;

CREATE TRIGGER IF NOT EXISTS guard_card_platform BEFORE UPDATE OF platform_id ON seller_cards
WHEN new.platform_id<>old.platform_id AND (EXISTS(SELECT 1 FROM offers WHERE card_id=old.id) OR EXISTS(SELECT 1 FROM seller_reviews WHERE card_id=old.id) OR EXISTS(SELECT 1 FROM seller_contacts WHERE card_id=old.id))
BEGIN SELECT RAISE(ABORT,'KSAN: source platform of populated card is immutable'); END;

CREATE TRIGGER IF NOT EXISTS guard_offer_parent BEFORE UPDATE OF card_id,product_id ON offers
WHEN (new.card_id<>old.card_id AND (EXISTS(SELECT 1 FROM offer_coverage WHERE offer_id=old.id) OR EXISTS(SELECT 1 FROM product_reviews WHERE offer_id=old.id)))
 OR (new.product_id<>old.product_id AND EXISTS(SELECT 1 FROM product_reviews WHERE offer_id=old.id))
BEGIN SELECT RAISE(ABORT,'KSAN: detach offer relations before changing its parents'); END;

CREATE TRIGGER IF NOT EXISTS old_seller_review_stats AFTER UPDATE OF card_id ON seller_reviews
WHEN new.card_id<>old.card_id BEGIN INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('card_stats',old.card_id); END;

CREATE TRIGGER IF NOT EXISTS old_product_review_stats AFTER UPDATE OF product_id ON product_reviews
WHEN new.product_id<>old.product_id BEGIN INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('product_stats',old.product_id); END;

CREATE TRIGGER IF NOT EXISTS offer_variant_insert BEFORE INSERT ON offers
 WHEN new.variant_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM product_variants WHERE id=new.variant_id AND product_id=new.product_id)
 BEGIN SELECT RAISE(ABORT,'KSAN: variant belongs to another product'); END;

CREATE TRIGGER IF NOT EXISTS offer_variant_update BEFORE UPDATE ON offers
 WHEN new.variant_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM product_variants WHERE id=new.variant_id AND product_id=new.product_id)
 BEGIN SELECT RAISE(ABORT,'KSAN: variant belongs to another product'); END;

CREATE TRIGGER IF NOT EXISTS variant_parent_update BEFORE UPDATE OF product_id ON product_variants
 WHEN new.product_id<>old.product_id AND EXISTS(SELECT 1 FROM offers WHERE variant_id=old.id)
 BEGIN SELECT RAISE(ABORT,'KSAN: referenced variant parent cannot change'); END;

CREATE TRIGGER IF NOT EXISTS rev_product_variants_insert AFTER INSERT ON product_variants BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers WHERE variant_id=new.id; END;

CREATE TRIGGER IF NOT EXISTS rev_product_variants_update AFTER UPDATE ON product_variants BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers WHERE variant_id=new.id; END;

CREATE TRIGGER IF NOT EXISTS rev_product_variants_delete AFTER DELETE ON product_variants BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers WHERE variant_id=old.id; END;

CREATE TRIGGER IF NOT EXISTS web_lock_meta_update BEFORE UPDATE ON meta WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_meta_delete BEFORE DELETE ON meta WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_platforms_update BEFORE UPDATE ON platforms WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_platforms_delete BEFORE DELETE ON platforms WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_platform_aliases_update BEFORE UPDATE ON platform_aliases WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_platform_aliases_delete BEFORE DELETE ON platform_aliases WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_platform_endpoints_update BEFORE UPDATE ON platform_endpoints WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_platform_endpoints_delete BEFORE DELETE ON platform_endpoints WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_sellers_update BEFORE UPDATE ON sellers WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_sellers_delete BEFORE DELETE ON sellers WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_seller_cards_update BEFORE UPDATE ON seller_cards WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_seller_cards_delete BEFORE DELETE ON seller_cards WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_seller_platform_rules_update BEFORE UPDATE ON seller_platform_rules WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_seller_platform_rules_delete BEFORE DELETE ON seller_platform_rules WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_seller_contacts_update BEFORE UPDATE ON seller_contacts WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_seller_contacts_delete BEFORE DELETE ON seller_contacts WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_merge_suggestions_update BEFORE UPDATE ON merge_suggestions WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_merge_suggestions_delete BEFORE DELETE ON merge_suggestions WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_merge_audit_update BEFORE UPDATE ON merge_audit WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_merge_audit_delete BEFORE DELETE ON merge_audit WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_products_update BEFORE UPDATE ON products WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_products_delete BEFORE DELETE ON products WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_product_variants_update BEFORE UPDATE ON product_variants WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_product_variants_delete BEFORE DELETE ON product_variants WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_offers_update BEFORE UPDATE ON offers WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_offers_delete BEFORE DELETE ON offers WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_offer_links_update BEFORE UPDATE ON offer_links WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_offer_links_delete BEFORE DELETE ON offer_links WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_photos_update BEFORE UPDATE ON photos WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_photos_delete BEFORE DELETE ON photos WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_countries_update BEFORE UPDATE ON countries WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_countries_delete BEFORE DELETE ON countries WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_cities_update BEFORE UPDATE ON cities WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_cities_delete BEFORE DELETE ON cities WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_city_aliases_update BEFORE UPDATE ON city_aliases WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_city_aliases_delete BEFORE DELETE ON city_aliases WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_districts_update BEFORE UPDATE ON districts WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_districts_delete BEFORE DELETE ON districts WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_district_aliases_update BEFORE UPDATE ON district_aliases WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_district_aliases_delete BEFORE DELETE ON district_aliases WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_platform_cities_update BEFORE UPDATE ON platform_cities WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_platform_cities_delete BEFORE DELETE ON platform_cities WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_platform_districts_update BEFORE UPDATE ON platform_districts WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_platform_districts_delete BEFORE DELETE ON platform_districts WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_offer_coverage_update BEFORE UPDATE ON offer_coverage WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_offer_coverage_delete BEFORE DELETE ON offer_coverage WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_seller_reviews_update BEFORE UPDATE ON seller_reviews WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_seller_reviews_delete BEFORE DELETE ON seller_reviews WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_product_reviews_update BEFORE UPDATE ON product_reviews WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_product_reviews_delete BEFORE DELETE ON product_reviews WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_rating_stats_update BEFORE UPDATE ON rating_stats WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_rating_stats_delete BEFORE DELETE ON rating_stats WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_search_aliases_update BEFORE UPDATE ON search_aliases WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_search_aliases_delete BEFORE DELETE ON search_aliases WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_search_documents_update BEFORE UPDATE ON search_documents WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_search_documents_delete BEFORE DELETE ON search_documents WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_dirty_update BEFORE UPDATE ON dirty WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_dirty_delete BEFORE DELETE ON dirty WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_imports_update BEFORE UPDATE ON imports WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_imports_delete BEFORE DELETE ON imports WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_promotion_rules_update BEFORE UPDATE ON promotion_rules WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_promotion_rules_delete BEFORE DELETE ON promotion_rules WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS changed_promotion_rules_insert AFTER INSERT ON promotion_rules BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; END;

CREATE TRIGGER IF NOT EXISTS changed_promotion_rules_update AFTER UPDATE ON promotion_rules BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; END;

CREATE TRIGGER IF NOT EXISTS changed_promotion_rules_delete AFTER DELETE ON promotion_rules BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; END;

CREATE TRIGGER IF NOT EXISTS web_lock_media_assets_update BEFORE UPDATE ON media_assets WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS web_lock_media_assets_delete BEFORE DELETE ON media_assets WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS changed_media_assets_insert AFTER INSERT ON media_assets BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; END;

CREATE TRIGGER IF NOT EXISTS changed_media_assets_update AFTER UPDATE ON media_assets BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; END;

CREATE TRIGGER IF NOT EXISTS changed_media_assets_delete AFTER DELETE ON media_assets BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; END;

CREATE TRIGGER IF NOT EXISTS promotion_target_insert BEFORE INSERT ON promotion_rules
 WHEN (new.target_type='platform' AND NOT EXISTS(SELECT 1 FROM platforms WHERE id=new.target_id))
 OR (new.target_type='seller' AND NOT EXISTS(SELECT 1 FROM sellers WHERE id=new.target_id))
 OR (new.target_type='product' AND NOT EXISTS(SELECT 1 FROM products WHERE id=new.target_id))
 OR (new.target_type='offer' AND NOT EXISTS(SELECT 1 FROM offers WHERE id=new.target_id))
 BEGIN SELECT RAISE(ABORT,'PROMOTION_TARGET_MISSING'); END;

CREATE TRIGGER IF NOT EXISTS promotion_target_update BEFORE UPDATE ON promotion_rules
 WHEN (new.target_type='platform' AND NOT EXISTS(SELECT 1 FROM platforms WHERE id=new.target_id))
 OR (new.target_type='seller' AND NOT EXISTS(SELECT 1 FROM sellers WHERE id=new.target_id))
 OR (new.target_type='product' AND NOT EXISTS(SELECT 1 FROM products WHERE id=new.target_id))
 OR (new.target_type='offer' AND NOT EXISTS(SELECT 1 FROM offers WHERE id=new.target_id))
 BEGIN SELECT RAISE(ABORT,'PROMOTION_TARGET_MISSING'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_packaging_units_insert AFTER INSERT ON packaging_units BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS hierarchy_packaging_units_update AFTER UPDATE ON packaging_units BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS hierarchy_packaging_units_delete AFTER DELETE ON packaging_units BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_packaging_units_update BEFORE UPDATE ON packaging_units WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_packaging_units_delete BEFORE DELETE ON packaging_units WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_categories_insert AFTER INSERT ON categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'card',id FROM seller_cards; END;

CREATE TRIGGER IF NOT EXISTS hierarchy_categories_update AFTER UPDATE ON categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'card',id FROM seller_cards; END;

CREATE TRIGGER IF NOT EXISTS hierarchy_categories_delete AFTER DELETE ON categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'card',id FROM seller_cards; END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_categories_update BEFORE UPDATE ON categories WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_categories_delete BEFORE DELETE ON categories WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_platform_categories_insert AFTER INSERT ON platform_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'card',id FROM seller_cards; END;

CREATE TRIGGER IF NOT EXISTS hierarchy_platform_categories_update AFTER UPDATE ON platform_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'card',id FROM seller_cards; END;

CREATE TRIGGER IF NOT EXISTS hierarchy_platform_categories_delete AFTER DELETE ON platform_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'card',id FROM seller_cards; END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_platform_categories_update BEFORE UPDATE ON platform_categories WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_platform_categories_delete BEFORE DELETE ON platform_categories WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_product_categories_insert AFTER INSERT ON product_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers WHERE product_id=new.product_id; END;

CREATE TRIGGER IF NOT EXISTS hierarchy_product_categories_update AFTER UPDATE ON product_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers WHERE product_id=new.product_id; END;

CREATE TRIGGER IF NOT EXISTS hierarchy_product_categories_delete AFTER DELETE ON product_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'offer',id FROM offers WHERE product_id=old.product_id; END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_product_categories_update BEFORE UPDATE ON product_categories WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_product_categories_delete BEFORE DELETE ON product_categories WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_seller_card_categories_insert AFTER INSERT ON seller_card_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('card',new.card_id); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_seller_card_categories_update AFTER UPDATE ON seller_card_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('card',new.card_id); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_seller_card_categories_delete AFTER DELETE ON seller_card_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('card',old.card_id); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_seller_card_categories_update BEFORE UPDATE ON seller_card_categories WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_seller_card_categories_delete BEFORE DELETE ON seller_card_categories WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_offer_categories_insert AFTER INSERT ON offer_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('offer',new.offer_id); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_offer_categories_update AFTER UPDATE ON offer_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('offer',new.offer_id); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_offer_categories_delete AFTER DELETE ON offer_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('offer',old.offer_id); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_offer_categories_update BEFORE UPDATE ON offer_categories WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_offer_categories_delete BEFORE DELETE ON offer_categories WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_offer_platform_categories_insert AFTER INSERT ON offer_platform_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('offer',new.offer_id); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_offer_platform_categories_update AFTER UPDATE ON offer_platform_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('offer',new.offer_id); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_offer_platform_categories_delete AFTER DELETE ON offer_platform_categories BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('offer',old.offer_id); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_offer_platform_categories_update BEFORE UPDATE ON offer_platform_categories WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_offer_platform_categories_delete BEFORE DELETE ON offer_platform_categories WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_platform_photos_insert AFTER INSERT ON platform_photos BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS hierarchy_platform_photos_update AFTER UPDATE ON platform_photos BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS hierarchy_platform_photos_delete AFTER DELETE ON platform_photos BEGIN UPDATE meta SET revision=revision+1 WHERE id=1;  END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_platform_photos_update BEFORE UPDATE ON platform_photos WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_lock_platform_photos_delete BEFORE DELETE ON platform_photos WHEN ksan_web_write()=1 AND old.is_edit_locked=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_pc_parent_insert BEFORE INSERT ON platform_categories WHEN new.parent_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM platform_categories p WHERE p.id=new.parent_id AND p.platform_id=new.platform_id) BEGIN SELECT RAISE(ABORT,'PLATFORM_CATEGORY_PARENT_MISMATCH'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_offer_pc_insert BEFORE INSERT ON offer_platform_categories WHEN NOT EXISTS(SELECT 1 FROM offers o JOIN seller_cards c ON c.id=o.card_id JOIN platform_categories p ON p.id=new.platform_category_id AND p.platform_id=c.platform_id WHERE o.id=new.offer_id) BEGIN SELECT RAISE(ABORT,'OFFER_CATEGORY_PLATFORM_MISMATCH'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_pc_parent_update BEFORE UPDATE ON platform_categories WHEN new.parent_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM platform_categories p WHERE p.id=new.parent_id AND p.platform_id=new.platform_id) BEGIN SELECT RAISE(ABORT,'PLATFORM_CATEGORY_PARENT_MISMATCH'); END;

CREATE TRIGGER IF NOT EXISTS hierarchy_offer_pc_update BEFORE UPDATE ON offer_platform_categories WHEN NOT EXISTS(SELECT 1 FROM offers o JOIN seller_cards c ON c.id=o.card_id JOIN platform_categories p ON p.id=new.platform_category_id AND p.platform_id=c.platform_id WHERE o.id=new.offer_id) BEGIN SELECT RAISE(ABORT,'OFFER_CATEGORY_PLATFORM_MISMATCH'); END;

CREATE TRIGGER IF NOT EXISTS parser_settings_locked_insert BEFORE INSERT ON parser_platform_settings
WHEN ksan_web_write()=1 AND EXISTS(SELECT 1 FROM platforms WHERE id=new.platform_id AND is_edit_locked=1)
BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS parser_settings_locked_update BEFORE UPDATE ON parser_platform_settings
WHEN ksan_web_write()=1 AND (old.is_edit_locked=1 OR EXISTS(SELECT 1 FROM platforms WHERE id=old.platform_id AND is_edit_locked=1))
BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS parser_accounts_locked_insert BEFORE INSERT ON parser_accounts
WHEN ksan_web_write()=1 AND EXISTS(SELECT 1 FROM platforms WHERE id=new.platform_id AND is_edit_locked=1)
BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS parser_accounts_locked_update BEFORE UPDATE ON parser_accounts
WHEN ksan_web_write()=1 AND (old.is_edit_locked=1 OR EXISTS(SELECT 1 FROM platforms WHERE id=old.platform_id AND is_edit_locked=1))
BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS parser_accounts_locked_delete BEFORE DELETE ON parser_accounts
WHEN ksan_web_write()=1 AND (old.is_edit_locked=1 OR EXISTS(SELECT 1 FROM platforms WHERE id=old.platform_id AND is_edit_locked=1))
BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS parser_settings_locked_delete BEFORE DELETE ON parser_platform_settings
WHEN ksan_web_write()=1 AND (old.is_edit_locked=1 OR EXISTS(SELECT 1 FROM platforms WHERE id=old.platform_id AND is_edit_locked=1))
BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS seller_profile_owner_insert BEFORE INSERT ON sellers WHEN NEW.profile_card_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM seller_cards WHERE id=NEW.profile_card_id AND seller_id=NEW.id) BEGIN SELECT RAISE(ABORT,'PROFILE_CARD_OWNER'); END;

CREATE TRIGGER IF NOT EXISTS seller_profile_owner_update BEFORE UPDATE OF profile_card_id ON sellers WHEN NEW.profile_card_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM seller_cards WHERE id=NEW.profile_card_id AND seller_id=NEW.id) BEGIN SELECT RAISE(ABORT,'PROFILE_CARD_OWNER'); END;

CREATE TRIGGER IF NOT EXISTS seller_profile_card_moved AFTER UPDATE OF seller_id ON seller_cards WHEN OLD.seller_id<>NEW.seller_id BEGIN UPDATE sellers SET profile_card_id=NULL WHERE id=OLD.seller_id AND profile_card_id=NEW.id; END;

CREATE TRIGGER IF NOT EXISTS seller_photo_owner_insert BEFORE INSERT ON sellers WHEN NEW.photo_card_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM seller_cards WHERE id=NEW.photo_card_id AND seller_id=NEW.id) BEGIN SELECT RAISE(ABORT,'PHOTO_CARD_OWNER'); END;

CREATE TRIGGER IF NOT EXISTS seller_photo_owner_update BEFORE UPDATE OF photo_card_id ON sellers WHEN NEW.photo_card_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM seller_cards WHERE id=NEW.photo_card_id AND seller_id=NEW.id) BEGIN SELECT RAISE(ABORT,'PHOTO_CARD_OWNER'); END;

CREATE TRIGGER IF NOT EXISTS seller_photo_card_moved AFTER UPDATE OF seller_id ON seller_cards WHEN OLD.seller_id<>NEW.seller_id BEGIN UPDATE sellers SET photo_card_id=NULL WHERE id=OLD.seller_id AND photo_card_id=NEW.id; END;

CREATE TRIGGER IF NOT EXISTS seller_profile_index_update AFTER UPDATE OF canonical_name,description_override ON sellers BEGIN INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT 'card',id FROM seller_cards WHERE seller_id=NEW.id; END;

CREATE TRIGGER IF NOT EXISTS revision_platform_units_insert AFTER INSERT ON platform_packaging_units BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; END;

CREATE TRIGGER IF NOT EXISTS revision_platform_units_update AFTER UPDATE ON platform_packaging_units BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; END;

CREATE TRIGGER IF NOT EXISTS revision_platform_units_delete AFTER DELETE ON platform_packaging_units BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; END;

CREATE TRIGGER IF NOT EXISTS lock_platform_units_update BEFORE UPDATE ON platform_packaging_units WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS lock_platform_units_delete BEFORE DELETE ON platform_packaging_units WHEN old.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS seller_name_card_insert AFTER INSERT ON seller_cards BEGIN
 INSERT OR REPLACE INTO seller_name_lookup VALUES(NEW.id,'card',ksan_fold(NEW.name));
 INSERT OR REPLACE INTO seller_name_lookup SELECT NEW.id,'seller',ksan_fold(canonical_name) FROM sellers WHERE id=NEW.seller_id;
END;

CREATE TRIGGER IF NOT EXISTS seller_name_card_update AFTER UPDATE OF name,seller_id ON seller_cards BEGIN
 INSERT OR REPLACE INTO seller_name_lookup VALUES(NEW.id,'card',ksan_fold(NEW.name));
 INSERT OR REPLACE INTO seller_name_lookup SELECT NEW.id,'seller',ksan_fold(canonical_name) FROM sellers WHERE id=NEW.seller_id;
END;

CREATE TRIGGER IF NOT EXISTS seller_name_profile_update AFTER UPDATE OF canonical_name ON sellers BEGIN
 INSERT OR REPLACE INTO seller_name_lookup SELECT id,'seller',ksan_fold(NEW.canonical_name) FROM seller_cards WHERE seller_id=NEW.id;
END;

CREATE TRIGGER IF NOT EXISTS media_moderation_insert AFTER INSERT ON media_assets
WHEN NEW.moderation_status<>'published' AND NEW.enabled=1 BEGIN UPDATE media_assets SET enabled=0 WHERE id=NEW.id; END;

CREATE TRIGGER IF NOT EXISTS media_moderation_update AFTER UPDATE OF moderation_status,enabled ON media_assets
WHEN NEW.moderation_status<>'published' AND NEW.enabled=1 BEGIN UPDATE media_assets SET enabled=0 WHERE id=NEW.id; END;

CREATE TRIGGER IF NOT EXISTS endpoint_health_changed AFTER UPDATE OF url,platform_id,parser_enabled,availability_status,status ON platform_endpoints
WHEN OLD.url<>NEW.url OR OLD.platform_id<>NEW.platform_id OR OLD.parser_enabled<>NEW.parser_enabled OR OLD.availability_status<>NEW.availability_status OR OLD.status<>NEW.status
BEGIN DELETE FROM platform_endpoint_health WHERE endpoint_id=NEW.id; END;

CREATE TRIGGER IF NOT EXISTS endpoint_health_settings_changed AFTER UPDATE OF proxy,collection_json ON parser_platform_settings
WHEN OLD.proxy<>NEW.proxy OR OLD.collection_json<>NEW.collection_json
BEGIN DELETE FROM platform_endpoint_health WHERE endpoint_id IN(SELECT id FROM platform_endpoints WHERE platform_id=NEW.platform_id); END;

CREATE TRIGGER IF NOT EXISTS endpoint_health_proxy_mode AFTER UPDATE OF proxy_enabled ON parser_platform_settings
WHEN OLD.proxy_enabled<>NEW.proxy_enabled
BEGIN DELETE FROM platform_endpoint_health WHERE endpoint_id IN(SELECT id FROM platform_endpoints WHERE platform_id=NEW.platform_id); END;

CREATE TRIGGER IF NOT EXISTS endpoint_monitor_flag_changed AFTER UPDATE OF check_enabled ON platform_endpoints
WHEN OLD.check_enabled<>NEW.check_enabled BEGIN DELETE FROM platform_endpoint_health WHERE endpoint_id=NEW.id; END;

CREATE TRIGGER IF NOT EXISTS revision_delivery_insert AFTER INSERT ON platform_delivery_types BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; END;

CREATE TRIGGER IF NOT EXISTS revision_delivery_update AFTER UPDATE ON platform_delivery_types BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; END;

CREATE TRIGGER IF NOT EXISTS revision_delivery_delete AFTER DELETE ON platform_delivery_types BEGIN UPDATE meta SET revision=revision+1 WHERE id=1; END;

CREATE TRIGGER IF NOT EXISTS lock_delivery_update BEFORE UPDATE ON platform_delivery_types WHEN OLD.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS lock_delivery_delete BEFORE DELETE ON platform_delivery_types WHEN OLD.is_edit_locked=1 AND ksan_web_write()=1 BEGIN SELECT RAISE(ABORT,'RECORD_LOCKED'); END;

CREATE TRIGGER IF NOT EXISTS delivery_owner_insert BEFORE INSERT ON inventory_positions WHEN NEW.platform_delivery_type_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM platform_delivery_types d JOIN platform_products p ON p.platform_id=d.platform_id WHERE p.id=NEW.source_id AND d.id=NEW.platform_delivery_type_id) BEGIN SELECT RAISE(ABORT,'DELIVERY_PLATFORM_MISMATCH'); END;

CREATE TRIGGER IF NOT EXISTS delivery_owner_update BEFORE UPDATE OF platform_delivery_type_id,source_id ON inventory_positions WHEN NEW.platform_delivery_type_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM platform_delivery_types d JOIN platform_products p ON p.platform_id=d.platform_id WHERE p.id=NEW.source_id AND d.id=NEW.platform_delivery_type_id) BEGIN SELECT RAISE(ABORT,'DELIVERY_PLATFORM_MISMATCH'); END;

INSERT OR IGNORE INTO meta(id,schema_version,instance_id,revision,indexed_revision,demo) VALUES(1,14,lower(hex(randomblob(16))),1,0,0);

INSERT OR IGNORE INTO packaging_units(id,code,name,symbol,dimension,base_multiplier,is_edit_locked,created_at,updated_at) VALUES(1,'piece','Штука','шт','count',1.0,0,NULL,NULL);

INSERT OR IGNORE INTO packaging_units(id,code,name,symbol,dimension,base_multiplier,is_edit_locked,created_at,updated_at) VALUES(2,'gram','Грамм','г','mass',1.0,0,NULL,NULL);

INSERT OR IGNORE INTO packaging_units(id,code,name,symbol,dimension,base_multiplier,is_edit_locked,created_at,updated_at) VALUES(3,'kilogram','Килограмм','кг','mass',1000.0,0,NULL,NULL);

INSERT OR IGNORE INTO packaging_units(id,code,name,symbol,dimension,base_multiplier,is_edit_locked,created_at,updated_at) VALUES(4,'unit','Единица','ед','count',1.0,0,NULL,NULL);

INSERT OR IGNORE INTO packaging_units(id,code,name,symbol,dimension,base_multiplier,is_edit_locked,created_at,updated_at) VALUES(5,'litre','Литр','л','volume',1000.0,0,NULL,NULL);

INSERT OR IGNORE INTO packaging_units(id,code,name,symbol,dimension,base_multiplier,is_edit_locked,created_at,updated_at) VALUES(6,'millilitre','Миллилитр','мл','volume',1.0,0,NULL,NULL);

INSERT OR IGNORE INTO packaging_units(id,code,name,symbol,dimension,base_multiplier,is_edit_locked,created_at,updated_at) VALUES(7,'metre','Метр','м','length',1000.0,0,NULL,NULL);
