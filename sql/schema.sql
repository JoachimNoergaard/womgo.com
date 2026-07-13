-- womgo.com — trip planner schema
-- MySQL / MariaDB, utf8mb4
--
-- If you previously installed an older version with `womgo_*` prefixed tables,
-- drop them before running this script:
--   DROP TABLE IF EXISTS womgo_trip_items, womgo_trips,
--                        womgo_login_tokens, womgo_pending_registrations,
--                        womgo_login_codes, womgo_users;

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS users (
    id            CHAR(36)        NOT NULL,
    name          VARCHAR(120)    NOT NULL DEFAULT '',
    email         VARCHAR(255)    NOT NULL,
    phone         VARCHAR(32)     NULL DEFAULT NULL,
    locale        VARCHAR(8)      NULL DEFAULT NULL,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login_at DATETIME        NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-shot magic-link tokens for existing users. Only the SHA-256 hash of the
-- token is stored; the plain value lives only in the verification URL we email.
-- Any earlier unconsumed token for the same user is removed when a new one is
-- issued, so a single most-recent link is always the one that works.
CREATE TABLE IF NOT EXISTS login_tokens (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id         CHAR(36)        NOT NULL,
    token_hash      CHAR(64)        NOT NULL,
    remember_device TINYINT(1)      NOT NULL DEFAULT 0,
    return_target   VARCHAR(255)    NOT NULL DEFAULT 'index.php',
    expires_at      DATETIME        NOT NULL,
    consumed_at     DATETIME        NULL DEFAULT NULL,
    requested_ip    VARCHAR(45)     NULL DEFAULT NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_login_tokens_hash (token_hash),
    KEY idx_login_tokens_user (user_id),
    KEY idx_login_tokens_expires (expires_at),
    CONSTRAINT fk_login_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pending email address changes: user requests a new email; we store the hash and
-- only update users.email after they click the link sent to the new address.
CREATE TABLE IF NOT EXISTS email_change_tokens (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id         CHAR(36)        NOT NULL,
    new_email       VARCHAR(255)    NOT NULL,
    token_hash      CHAR(64)        NOT NULL,
    expires_at      DATETIME        NOT NULL,
    consumed_at     DATETIME        NULL DEFAULT NULL,
    requested_ip    VARCHAR(45)     NULL DEFAULT NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_email_change_hash (token_hash),
    KEY idx_email_change_user (user_id),
    KEY idx_email_change_expires (expires_at),
    CONSTRAINT fk_email_change_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Long-lived “keep me signed in” tokens (hashed); one row per browser/device.
CREATE TABLE IF NOT EXISTS remember_devices (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id         CHAR(36)        NOT NULL,
    token_hash      CHAR(64)        NOT NULL,
    expires_at      DATETIME        NOT NULL,
    last_used_at    DATETIME        NULL DEFAULT NULL,
    user_agent      VARCHAR(255)    NULL DEFAULT NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_remember_devices_hash (token_hash),
    KEY idx_remember_devices_user (user_id),
    KEY idx_remember_devices_expires (expires_at),
    CONSTRAINT fk_remember_devices_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pending registrations hold name + email for a user that hasn't been created
-- yet. When the magic link is clicked we move them into `users` and record
-- the new user id back on this row so the original tab can detect the
-- verification by id and complete its sign-in.
CREATE TABLE IF NOT EXISTS pending_registrations (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    token_hash      CHAR(64)        NOT NULL,
    name            VARCHAR(120)    NOT NULL,
    email           VARCHAR(255)    NOT NULL,
    remember_device TINYINT(1)      NOT NULL DEFAULT 0,
    return_target   VARCHAR(255)    NOT NULL DEFAULT 'index.php',
    expires_at      DATETIME        NOT NULL,
    user_id         CHAR(36)        NULL DEFAULT NULL,
    requested_ip    VARCHAR(45)     NULL DEFAULT NULL,
    locale          VARCHAR(8)      NULL DEFAULT NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_pending_hash (token_hash),
    KEY idx_pending_email (email),
    KEY idx_pending_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trips (
    id            CHAR(36)        NOT NULL,
    owner_user_id CHAR(36)        NOT NULL,
    name          VARCHAR(160)    NOT NULL,
    destination   VARCHAR(200)    NOT NULL DEFAULT '',
    start_date    DATE            NULL DEFAULT NULL,
    end_date      DATE            NULL DEFAULT NULL,
    description   TEXT            NULL,
    general_notes TEXT            NULL,
    custom_link_label   VARCHAR(80)  NULL DEFAULT NULL,
    custom_link_url     VARCHAR(500) NULL DEFAULT NULL,
    custom_link_2_label VARCHAR(80)  NULL DEFAULT NULL,
    custom_link_2_url   VARCHAR(500) NULL DEFAULT NULL,
    image_path    VARCHAR(255)    NULL DEFAULT NULL,
    image_name    VARCHAR(255)    NULL DEFAULT NULL,
    image_mime    VARCHAR(255)    NULL DEFAULT NULL,
    image_size    INT UNSIGNED    NULL DEFAULT NULL,
    map_points    TEXT            NULL DEFAULT NULL,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_trips_owner (owner_user_id),
    CONSTRAINT fk_trips_owner FOREIGN KEY (owner_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Trip participants invited to help plan (owner is trips.owner_user_id).
CREATE TABLE IF NOT EXISTS trip_members (
    trip_id     CHAR(36)        NOT NULL,
    user_id     CHAR(36)        NOT NULL,
    role        VARCHAR(16)     NOT NULL DEFAULT 'editor',
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (trip_id, user_id),
    KEY idx_trip_members_user (user_id),
    CONSTRAINT fk_trip_members_trip FOREIGN KEY (trip_id) REFERENCES trips (id) ON DELETE CASCADE,
    CONSTRAINT fk_trip_members_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pending participant invites by email (claimed when the user signs up).
CREATE TABLE IF NOT EXISTS trip_member_invites (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    trip_id             CHAR(36)        NOT NULL,
    email               VARCHAR(255)    NOT NULL,
    role                VARCHAR(16)     NOT NULL DEFAULT 'editor',
    invited_by_user_id  CHAR(36)        NOT NULL,
    created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_trip_member_invite_email (trip_id, email),
    KEY idx_trip_member_invites_email (email),
    CONSTRAINT fk_trip_member_invites_trip FOREIGN KEY (trip_id) REFERENCES trips (id) ON DELETE CASCADE,
    CONSTRAINT fk_trip_member_invites_inviter FOREIGN KEY (invited_by_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Named itinerary sections (no date) for grouping undated items.
CREATE TABLE IF NOT EXISTS itinerary_sections (
    id          CHAR(36)        NOT NULL,
    trip_id     CHAR(36)        NOT NULL,
    title       VARCHAR(200)    NOT NULL,
    sort_order  INT UNSIGNED    NOT NULL DEFAULT 0,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_itinerary_sections_trip (trip_id, sort_order),
    CONSTRAINT fk_itinerary_sections_trip FOREIGN KEY (trip_id) REFERENCES trips (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trip_items (
    id          CHAR(36)        NOT NULL,
    trip_id     CHAR(36)        NOT NULL,
    section_id  CHAR(36)        NULL DEFAULT NULL,
    item_date   DATE            NULL DEFAULT NULL,
    item_end_date DATE          NULL DEFAULT NULL,
    item_time   TIME            NULL DEFAULT NULL,
    duration_minutes INT UNSIGNED NULL DEFAULT NULL,
    item_type   VARCHAR(24)     NOT NULL DEFAULT 'activity',
    transport_mode VARCHAR(24)  NULL DEFAULT NULL,
    flight_number VARCHAR(16)  NULL DEFAULT NULL,
    title       VARCHAR(200)    NOT NULL,
    location    VARCHAR(200)    NOT NULL DEFAULT '',
    website     VARCHAR(500)    NULL DEFAULT NULL,
    rating      TINYINT UNSIGNED NULL DEFAULT NULL,
    review_notes TEXT           NULL,
    notes       TEXT            NULL,
    price_amount DECIMAL(12,2)  NULL DEFAULT NULL,
    price_currency CHAR(3)      NULL DEFAULT NULL,
    in_google_wallet TINYINT(1) NOT NULL DEFAULT 0,
    sort_order  INT UNSIGNED    NOT NULL DEFAULT 0,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_trip_items_trip (trip_id, item_date, item_time, sort_order),
    KEY idx_trip_items_type (trip_id, item_type),
    KEY idx_trip_items_section (section_id, sort_order),
    CONSTRAINT fk_trip_items_trip FOREIGN KEY (trip_id) REFERENCES trips (id) ON DELETE CASCADE,
    CONSTRAINT fk_trip_items_section FOREIGN KEY (section_id) REFERENCES itinerary_sections (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Attachments for itinerary items (any file type).
CREATE TABLE IF NOT EXISTS item_attachments (
    id            CHAR(36)        NOT NULL,
    item_id       CHAR(36)        NOT NULL,
    file_path     VARCHAR(255)    NOT NULL,
    original_name VARCHAR(255)    NOT NULL,
    mime_type     VARCHAR(255)    NULL DEFAULT NULL,
    file_size     INT UNSIGNED    NULL DEFAULT NULL,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_item_attachments_item (item_id),
    CONSTRAINT fk_item_attachments_item FOREIGN KEY (item_id) REFERENCES trip_items (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Files attached to a trip's overall "Notes & tips" (not tied to an itinerary item).
CREATE TABLE IF NOT EXISTS trip_attachments (
    id            CHAR(36)        NOT NULL,
    trip_id       CHAR(36)        NOT NULL,
    file_path     VARCHAR(255)    NOT NULL,
    original_name VARCHAR(255)    NOT NULL,
    mime_type     VARCHAR(255)    NULL DEFAULT NULL,
    file_size     INT UNSIGNED    NULL DEFAULT NULL,
    created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_trip_attachments_trip (trip_id),
    CONSTRAINT fk_trip_attachments_trip FOREIGN KEY (trip_id) REFERENCES trips (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Existing databases: preferred interface language (e.g. 'en', 'da')
-- ALTER TABLE users ADD COLUMN locale VARCHAR(8) NULL DEFAULT NULL AFTER email;

-- Existing databases: remember the language chosen during registration so the
-- created user starts in the right locale (added automatically by the app too).
-- ALTER TABLE pending_registrations ADD COLUMN locale VARCHAR(8) NULL DEFAULT NULL AFTER requested_ip;

-- Existing databases: add rating column if missing
-- ALTER TABLE trip_items ADD COLUMN rating TINYINT UNSIGNED NULL DEFAULT NULL AFTER location;

-- Existing databases: short "review notes" left when rating an item
-- ALTER TABLE trip_items ADD COLUMN review_notes TEXT NULL DEFAULT NULL AFTER rating;

-- Existing databases: optional website link for an itinerary item
-- ALTER TABLE trip_items ADD COLUMN website VARCHAR(500) NULL DEFAULT NULL AFTER location;

-- Existing databases: accommodation check-out / end date
-- ALTER TABLE trip_items ADD COLUMN item_end_date DATE NULL DEFAULT NULL AFTER item_date;

-- Existing databases: optional item duration
-- ALTER TABLE trip_items ADD COLUMN duration_minutes INT UNSIGNED NULL DEFAULT NULL AFTER item_time;

-- Existing databases: flight number for flight transport items
-- ALTER TABLE trip_items ADD COLUMN flight_number VARCHAR(16) NULL DEFAULT NULL AFTER transport_mode;

-- Existing databases: ticket/voucher stored in Google Wallet
-- ALTER TABLE trip_items ADD COLUMN in_google_wallet TINYINT(1) NOT NULL DEFAULT 0 AFTER notes;
-- Existing databases: optional price on itinerary items
-- ALTER TABLE trip_items ADD COLUMN price_amount DECIMAL(12,2) NULL DEFAULT NULL AFTER notes;
-- ALTER TABLE trip_items ADD COLUMN price_currency CHAR(3) NULL DEFAULT NULL AFTER price_amount;

-- Existing databases: add trip_members table if missing
-- CREATE TABLE trip_members ( ... ) — see definition above;

-- Existing databases: optional named links in trip header (up to two)
-- ALTER TABLE trips ADD COLUMN custom_link_2_label VARCHAR(80) NULL DEFAULT NULL AFTER custom_link_url;
-- ALTER TABLE trips ADD COLUMN custom_link_2_url VARCHAR(500) NULL DEFAULT NULL AFTER custom_link_2_label;

-- Existing databases: notes & tips shown at the bottom of the trip page
-- ALTER TABLE trips ADD COLUMN general_notes TEXT NULL DEFAULT NULL AFTER description;

-- Existing databases: files attached to a trip's notes & tips
-- CREATE TABLE trip_attachments ( ... ) — see definition above;

-- Existing databases: replace guessable integer attachment ids with UUIDs (run per table):
-- ALTER TABLE item_attachments ADD COLUMN uuid_id CHAR(36) NULL AFTER id;
-- UPDATE item_attachments SET uuid_id = LOWER(UUID()) WHERE uuid_id IS NULL;
-- ALTER TABLE item_attachments DROP PRIMARY KEY, DROP COLUMN id, CHANGE uuid_id id CHAR(36) NOT NULL, ADD PRIMARY KEY (id);
-- (repeat the same four steps for trip_attachments)

-- Existing databases: geo pointers placed on a map for the trip (JSON array)
-- ALTER TABLE trips ADD COLUMN map_points TEXT NULL DEFAULT NULL AFTER image_size;

-- Existing databases: pending participant invites by email
-- CREATE TABLE trip_member_invites ( ... ) — see definition above;

-- Existing databases: “keep me signed in” device tokens
-- CREATE TABLE remember_devices ( ... ) — see definition above;

-- Log daily itinerary digest emails (one per user / trip / digest date).
CREATE TABLE IF NOT EXISTS itinerary_digest_log (
    user_id      CHAR(36)        NOT NULL,
    trip_id      CHAR(36)        NOT NULL,
    digest_date  DATE            NOT NULL,
    sent_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, trip_id, digest_date),
    KEY idx_digest_log_date (digest_date),
    CONSTRAINT fk_digest_log_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_digest_log_trip FOREIGN KEY (trip_id) REFERENCES trips (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Users who opted out of tomorrow’s plan emails for a specific trip.
CREATE TABLE IF NOT EXISTS trip_digest_opt_out (
    user_id      CHAR(36)        NOT NULL,
    trip_id      CHAR(36)        NOT NULL,
    opted_out_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, trip_id),
    KEY idx_trip_digest_opt_out_trip (trip_id),
    CONSTRAINT fk_trip_digest_opt_out_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_trip_digest_opt_out_trip FOREIGN KEY (trip_id) REFERENCES trips (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Log nightly rating reminder emails (one per user / trip / reminder date).
CREATE TABLE IF NOT EXISTS rating_reminder_log (
    user_id       CHAR(36)        NOT NULL,
    trip_id       CHAR(36)        NOT NULL,
    reminder_date DATE            NOT NULL,
    sent_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, trip_id, reminder_date),
    KEY idx_rating_reminder_log_date (reminder_date),
    CONSTRAINT fk_rating_reminder_log_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_rating_reminder_log_trip FOREIGN KEY (trip_id) REFERENCES trips (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Users who opted out of nightly rating reminder emails for a specific trip.
CREATE TABLE IF NOT EXISTS trip_rating_reminder_opt_out (
    user_id      CHAR(36)        NOT NULL,
    trip_id      CHAR(36)        NOT NULL,
    opted_out_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, trip_id),
    KEY idx_trip_rating_reminder_opt_out_trip (trip_id),
    CONSTRAINT fk_trip_rating_reminder_opt_out_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_trip_rating_reminder_opt_out_trip FOREIGN KEY (trip_id) REFERENCES trips (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Warnings dismissed for a trip (missing accommodation nights, schedule overlaps, etc.).
CREATE TABLE IF NOT EXISTS trip_warning_ignores (
    trip_id             CHAR(36)        NOT NULL,
    warning_key         VARCHAR(120)    NOT NULL,
    ignored_by_user_id  CHAR(36)        NULL DEFAULT NULL,
    ignored_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (trip_id, warning_key),
    KEY idx_trip_warning_ignores_user (ignored_by_user_id),
    CONSTRAINT fk_trip_warning_ignores_trip FOREIGN KEY (trip_id) REFERENCES trips (id) ON DELETE CASCADE,
    CONSTRAINT fk_trip_warning_ignores_user FOREIGN KEY (ignored_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Existing databases: trip digest email opt-out
-- CREATE TABLE trip_digest_opt_out ( ... ) — see definition above;

-- Existing databases: nightly rating reminder log and opt-out
-- CREATE TABLE rating_reminder_log ( ... ) — see definition above;
-- CREATE TABLE trip_rating_reminder_opt_out ( ... ) — see definition above;

-- Existing databases: ignored trip warnings
-- CREATE TABLE trip_warning_ignores ( ... ) — see definition above;

-- Packing lists: a user's reusable checklists, grouped into sections with items.
CREATE TABLE IF NOT EXISTS packing_lists (
    id          CHAR(36)        NOT NULL,
    user_id     CHAR(36)        NOT NULL,
    name        VARCHAR(160)    NOT NULL,
    share_token CHAR(32)        NULL DEFAULT NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_packing_lists_user (user_id),
    UNIQUE KEY uniq_packing_lists_share (share_token),
    CONSTRAINT fk_packing_lists_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Existing databases: public read-only share link for a packing list
-- ALTER TABLE packing_lists ADD COLUMN share_token CHAR(32) NULL DEFAULT NULL;
-- CREATE UNIQUE INDEX uniq_packing_lists_share ON packing_lists (share_token);

CREATE TABLE IF NOT EXISTS packing_sections (
    id          CHAR(36)        NOT NULL,
    list_id     CHAR(36)        NOT NULL,
    name        VARCHAR(160)    NOT NULL,
    is_checked  TINYINT(1)      NOT NULL DEFAULT 0,
    sort_order  INT UNSIGNED    NOT NULL DEFAULT 0,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_packing_sections_list (list_id, sort_order),
    CONSTRAINT fk_packing_sections_list FOREIGN KEY (list_id) REFERENCES packing_lists (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS packing_items (
    id          CHAR(36)        NOT NULL,
    section_id  CHAR(36)        NOT NULL,
    name        VARCHAR(200)    NOT NULL,
    is_checked  TINYINT(1)      NOT NULL DEFAULT 0,
    sort_order  INT UNSIGNED    NOT NULL DEFAULT 0,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_packing_items_section (section_id, sort_order),
    CONSTRAINT fk_packing_items_section FOREIGN KEY (section_id) REFERENCES packing_sections (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
