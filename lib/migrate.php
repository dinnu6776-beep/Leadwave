<?php
declare(strict_types=1);

/** Idempotent schema upgrades (v1 -> v1.1 -> Phase 2). Safe to run many times. Returns a log of what changed. */
function lw_migrate(): array
{
    $log = [];
    $hasCol = fn(string $t, string $c) => (bool)val(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$t, $c]);
    $hasIdx = fn(string $t, string $idx) => (bool)val(
        'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$t, $idx]);
    $hasTable = fn(string $t) => (bool)val(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]);

    $cols = [
        ['wa_accounts', 'receipt_template_id', 'INT UNSIGNED NULL'],
        ['wa_accounts', 'portfolio_id', 'VARCHAR(80) NULL'],
        // v1.1
        ['workspaces', 'trial_ends_at', 'DATETIME NULL AFTER status'],
        ['workspaces', 'phone', 'VARCHAR(32) NULL'],
        ['workspaces', 'industry', 'VARCHAR(60) NULL'],
        ['workspaces', 'signup_source', 'VARCHAR(255) NULL'],
        ['templates', 'header_format', 'VARCHAR(10) NULL'],
        ['templates', 'header_media_url', 'VARCHAR(500) NULL'],
        ['templates', 'header_media_id', 'VARCHAR(80) NULL'],
        ['templates', 'header_media_uploaded_at', 'DATETIME NULL'],
        ['messages', 'media_path', 'VARCHAR(500) NULL AFTER sent_by_user_id'],
        ['messages', 'media_mime', 'VARCHAR(100) NULL AFTER media_path'],
        ['messages', 'media_filename', 'VARCHAR(255) NULL AFTER media_mime'],

        // Phase 2: Workspaces settings, business hours, caps, commerce defaults
        ['workspaces', 'timezone', "VARCHAR(60) NOT NULL DEFAULT 'Asia/Kolkata'"],
        ['workspaces', 'currency', "VARCHAR(10) NOT NULL DEFAULT 'INR'"],
        ['workspaces', 'business_hours_json', 'TEXT NULL'],
        ['workspaces', 'holidays_json', 'TEXT NULL'],
        ['workspaces', 'away_message', 'VARCHAR(1000) NULL'],
        ['workspaces', 'freq_cap_days', 'INT NOT NULL DEFAULT 7'],
        ['workspaces', 'daily_auto_cap', 'INT NOT NULL DEFAULT 10'],
        ['workspaces', 'assignment_mode', "VARCHAR(20) NOT NULL DEFAULT 'manual'"],
        ['workspaces', 'last_assigned_user_id', 'INT UNSIGNED NULL'],
        ['workspaces', 'free_shipping_threshold', 'DECIMAL(10,2) NOT NULL DEFAULT 999.00'],
        ['workspaces', 'shipping_fee', 'DECIMAL(10,2) NOT NULL DEFAULT 60.00'],
        ['workspaces', 'rep_alert_phone', 'VARCHAR(32) NULL'],
        ['workspaces', 'owner_summary_phone', 'VARCHAR(32) NULL'],
        ['workspaces', 'owner_summary_hour', 'TINYINT UNSIGNED NULL'],
        ['workspaces', 'owner_summary_last_sent', 'DATE NULL'],

        // Phase 2: WA Accounts limits & catalog
        ['wa_accounts', 'messaging_limit', 'INT NOT NULL DEFAULT 250'],
        ['wa_accounts', 'catalog_id', 'VARCHAR(60) NULL'],
        ['wa_accounts', 'business_verification', 'VARCHAR(40) NULL'],

        // Phase 2: Contacts enrichment, segments & consent
        ['contacts', 'customer_type', "VARCHAR(20) NOT NULL DEFAULT 'unknown'"],
        ['contacts', 'city', 'VARCHAR(100) NULL'],
        ['contacts', 'pincode', 'VARCHAR(20) NULL'],
        ['contacts', 'address', 'TEXT NULL'],
        ['contacts', 'custom_fields', 'MEDIUMTEXT NULL'],
        ['contacts', 'ad_campaign_name', 'VARCHAR(190) NULL'],
        ['contacts', 'ad_set_name', 'VARCHAR(190) NULL'],
        ['contacts', 'ad_name', 'VARCHAR(190) NULL'],
        ['contacts', 'last_order_at', 'DATETIME NULL'],
        ['contacts', 'last_marketing_at', 'DATETIME NULL'],
        ['contacts', 'opted_out_at', 'DATETIME NULL'],

        // Phase 2: Conversations windows & workflow state
        ['conversations', 'fep_expires_at', 'DATETIME NULL'],
        ['conversations', 'active_workflow_run_id', 'BIGINT UNSIGNED NULL'],
        ['conversations', 'bot_paused_until', 'DATETIME NULL'],
        ['conversations', 'away_sent_at', 'DATETIME NULL'],

        // Phase 2: Messages billing & attribution
        ['messages', 'billable', 'TINYINT(1) NULL'],
        ['messages', 'pricing_category', 'VARCHAR(30) NULL'],
        ['messages', 'estimated_cost_inr', 'DECIMAL(10,4) NULL'],
        ['messages', 'broadcast_id', 'INT UNSIGNED NULL'],
        ['messages', 'workflow_id', 'INT UNSIGNED NULL'],

        // Phase 2: Campaign-grade broadcasts
        ['broadcasts', 'segment_id', 'INT UNSIGNED NULL'],
        ['broadcasts', 'filter_json', 'TEXT NULL'],
        ['broadcasts', 'var_map_json', 'TEXT NULL'],
        ['broadcasts', 'scheduled_at', 'DATETIME NULL'],
        ['broadcasts', 'excluded_optout', 'INT NOT NULL DEFAULT 0'],
        ['broadcasts', 'excluded_freq', 'INT NOT NULL DEFAULT 0'],
        ['broadcasts', 'estimated_cost_inr', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00'],
        ['broadcasts', 'replied', 'INT NOT NULL DEFAULT 0'],
        ['broadcasts', 'optouts', 'INT NOT NULL DEFAULT 0'],
        ['broadcasts', 'reply_workflow_id', 'INT UNSIGNED NULL'],
        ['broadcasts', 'reply_keyword', 'VARCHAR(80) NULL'],

        // Phase 2: Broadcast recipients throttling & retries
        ['broadcast_recipients', 'scheduled_day', 'DATE NULL'],
        ['broadcast_recipients', 'attempts', 'TINYINT UNSIGNED NOT NULL DEFAULT 0'],
        ['broadcast_recipients', 'next_retry_at', 'DATETIME NULL'],
        ['broadcast_recipients', 'replied_at', 'DATETIME NULL'],

        // Mid-flow quiet-chat reminder timestamps
        ['workflow_runs', 'reminded_2h_at', 'DATETIME NULL'],
        ['workflow_runs', 'reminded_24h_at', 'DATETIME NULL'],

        // Lead outcomes sent to Marketio
        ['conversations', 'junk_reason', 'VARCHAR(30) NULL'],
        ['conversations', 'outcome_stage', 'VARCHAR(20) NULL'],
        ['conversations', 'outcome_value', 'DECIMAL(12,2) NULL'],
        ['conversations', 'outcome_junk_reason', 'VARCHAR(30) NULL'],
        ['conversations', 'outcome_sent_at', 'DATETIME NULL'],
    ];

    foreach ($cols as [$t, $c, $def]) {
        if ($hasTable($t) && !$hasCol($t, $c)) {
            db()->exec("ALTER TABLE `$t` ADD COLUMN `$c` $def");
            $log[] = "Added $t.$c";
        }
    }

    // Lead stages: add Site visit and Junk (kept as ENUM so existing indexes stay valid)
    $stageType = strtolower((string)val('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['conversations', 'lead_stage']));
    if ($stageType !== '' && (!str_contains($stageType, "'site_visit'") || !str_contains($stageType, "'junk'"))) {
        db()->exec("ALTER TABLE `conversations` MODIFY COLUMN `lead_stage` ENUM('new','contacted','qualified','site_visit','won','lost','junk') NOT NULL DEFAULT 'new'");
        $log[] = 'Added Site visit and Junk lead stages';
    }

    // Widen broadcasts.status from strict ENUM to VARCHAR(20) so 'scheduled' & 'paused' work cleanly
    $bcStatusType = (string)val('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['broadcasts', 'status']);
    if (str_starts_with(strtolower($bcStatusType), 'enum')) {
        db()->exec("ALTER TABLE `broadcasts` MODIFY COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'draft'");
        $log[] = 'Upgraded broadcasts.status to VARCHAR(20)';
    }

    if ($hasTable('broadcast_recipients') && !$hasIdx('broadcast_recipients', 'idx_br_wamid')) {
        db()->exec('ALTER TABLE `broadcast_recipients` ADD KEY `idx_br_wamid` (`wamid`)');
        $log[] = 'Added index broadcast_recipients.idx_br_wamid';
    }
    if ($hasTable('messages') && !$hasIdx('messages', 'idx_msg_created')) {
        db()->exec('ALTER TABLE `messages` ADD KEY `idx_msg_created` (`created_at`, `pricing_category`)');
        $log[] = 'Added index messages.idx_msg_created';
    }

    $tables = [
        'webhook_jobs' => "CREATE TABLE IF NOT EXISTS webhook_jobs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            event_key CHAR(64) NOT NULL UNIQUE,
            kind VARCHAR(24) NOT NULL,
            body LONGTEXT NOT NULL,
            state VARCHAR(16) NOT NULL DEFAULT 'pending',
            error_text VARCHAR(500) NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY due (state,id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'site_leads' => "CREATE TABLE IF NOT EXISTS site_leads (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            kind VARCHAR(20) NOT NULL DEFAULT 'lead',
            name VARCHAR(120) NULL,
            business VARCHAR(150) NULL,
            email VARCHAR(190) NULL,
            phone VARCHAR(32) NULL,
            message TEXT NULL,
            utm VARCHAR(500) NULL,
            ip VARCHAR(45) NULL,
            workspace_id INT UNSIGNED NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'new',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY (created_at), KEY (ip, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'landing_pages' => "CREATE TABLE IF NOT EXISTS landing_pages (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            workspace_id INT UNSIGNED NOT NULL,
            wa_account_id INT UNSIGNED NULL,
            slug VARCHAR(64) NOT NULL UNIQUE,
            title VARCHAR(150) NOT NULL,
            template VARCHAR(20) NOT NULL DEFAULT 'split',
            data MEDIUMTEXT NULL,
            status ENUM('draft','published') NOT NULL DEFAULT 'draft',
            views INT UNSIGNED NOT NULL DEFAULT 0,
            submissions INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL,
            KEY (workspace_id),
            CONSTRAINT fk_lp_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'lp_submissions' => "CREATE TABLE IF NOT EXISTS lp_submissions (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            landing_page_id INT UNSIGNED NOT NULL,
            workspace_id INT UNSIGNED NOT NULL,
            contact_id INT UNSIGNED NULL,
            name VARCHAR(150) NULL,
            phone VARCHAR(32) NULL,
            email VARCHAR(190) NULL,
            fields TEXT NULL,
            opted_in TINYINT(1) NOT NULL DEFAULT 0,
            utm VARCHAR(500) NULL,
            ip VARCHAR(45) NULL,
            wa_status VARCHAR(20) NULL,
            wa_error VARCHAR(500) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY (landing_page_id, created_at), KEY (ip, created_at),
            CONSTRAINT fk_lps_lp FOREIGN KEY (landing_page_id) REFERENCES landing_pages(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'login_attempts' => "CREATE TABLE IF NOT EXISTS login_attempts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ip VARCHAR(45) NOT NULL,
            email VARCHAR(190) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_la_ip (ip, created_at),
            KEY idx_la_email (email, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'password_resets' => "CREATE TABLE IF NOT EXISTS password_resets (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY (user_id),
            CONSTRAINT fk_pr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'consent_log' => "CREATE TABLE IF NOT EXISTS consent_log (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            workspace_id INT UNSIGNED NOT NULL,
            contact_id INT UNSIGNED NOT NULL,
            action VARCHAR(20) NOT NULL,
            source VARCHAR(120) NOT NULL,
            detail VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_cl_contact (contact_id, created_at),
            KEY idx_cl_ws (workspace_id, created_at),
            CONSTRAINT fk_cl_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
            CONSTRAINT fk_cl_ct FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'rate_cards' => "CREATE TABLE IF NOT EXISTS rate_cards (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            country VARCHAR(10) NOT NULL UNIQUE,
            currency VARCHAR(10) NOT NULL DEFAULT 'INR',
            marketing_rate DECIMAL(10,4) NOT NULL DEFAULT 0.8800,
            utility_rate DECIMAL(10,4) NOT NULL DEFAULT 0.1250,
            authentication_rate DECIMAL(10,4) NOT NULL DEFAULT 0.1250,
            service_rate DECIMAL(10,4) NOT NULL DEFAULT 0.3000,
            free_service_monthly INT NOT NULL DEFAULT 1000,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'segments' => "CREATE TABLE IF NOT EXISTS segments (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            workspace_id INT UNSIGNED NOT NULL,
            name VARCHAR(120) NOT NULL,
            filter_json TEXT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY (workspace_id),
            CONSTRAINT fk_seg_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'outbound_queue' => "CREATE TABLE IF NOT EXISTS outbound_queue (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            workspace_id INT UNSIGNED NOT NULL,
            wa_account_id INT UNSIGNED NOT NULL,
            contact_id INT UNSIGNED NOT NULL,
            conversation_id INT UNSIGNED NULL,
            idempotency_key VARCHAR(120) NOT NULL UNIQUE,
            priority TINYINT UNSIGNED NOT NULL DEFAULT 5,
            channel_mode VARCHAR(20) NOT NULL DEFAULT 'auto',
            msg_type VARCHAR(20) NOT NULL DEFAULT 'text',
            payload_json MEDIUMTEXT NOT NULL,
            fallback_template_id INT UNSIGNED NULL,
            fallback_params_json TEXT NULL,
            category VARCHAR(20) NOT NULL DEFAULT 'service',
            broadcast_id INT UNSIGNED NULL,
            broadcast_recipient_id BIGINT UNSIGNED NULL,
            workflow_run_id BIGINT UNSIGNED NULL,
            automation_id INT UNSIGNED NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'queued',
            run_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 3,
            worker_id VARCHAR(40) NULL,
            locked_at DATETIME NULL,
            wamid VARCHAR(190) NULL,
            error_text VARCHAR(500) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_oq_due (status, run_at, priority),
            KEY idx_oq_ws (workspace_id, status),
            KEY idx_oq_acct_sent (wa_account_id, status, run_at),
            CONSTRAINT fk_oq_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'workspace_integrations' => "CREATE TABLE IF NOT EXISTS workspace_integrations (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            workspace_id INT UNSIGNED NOT NULL UNIQUE,
            razorpay_key_id VARCHAR(80) NULL,
            razorpay_key_secret_enc TEXT NULL,
            razorpay_webhook_secret_enc TEXT NULL,
            upi_vpa VARCHAR(100) NULL,
            cod_enabled TINYINT(1) NOT NULL DEFAULT 1,
            sheets_webhook_url VARCHAR(500) NULL,
            sheets_leads_map_json TEXT NULL,
            sheets_orders_map_json TEXT NULL,
            meta_ads_token_enc TEXT NULL,
            meta_dataset_id VARCHAR(60) NULL,
            meta_capi_enabled TINYINT(1) NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_wi_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'products' => "CREATE TABLE IF NOT EXISTS products (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            workspace_id INT UNSIGNED NOT NULL,
            sku VARCHAR(60) NOT NULL,
            name VARCHAR(150) NOT NULL,
            category VARCHAR(80) NULL,
            description VARCHAR(500) NULL,
            price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            unit VARCHAR(40) NULL,
            in_stock TINYINT(1) NOT NULL DEFAULT 1,
            image_url VARCHAR(500) NULL,
            sort_order INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_ws_sku (workspace_id, sku),
            KEY (workspace_id, in_stock, sort_order),
            CONSTRAINT fk_prod_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'carts' => "CREATE TABLE IF NOT EXISTS carts (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            workspace_id INT UNSIGNED NOT NULL,
            conversation_id INT UNSIGNED NOT NULL UNIQUE,
            contact_id INT UNSIGNED NOT NULL,
            items_json MEDIUMTEXT NOT NULL,
            subtotal DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            reminded_2h_at DATETIME NULL,
            reminded_24h_at DATETIME NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_cart_abandon (status, updated_at),
            CONSTRAINT fk_cart_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
            CONSTRAINT fk_cart_conv FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'orders' => "CREATE TABLE IF NOT EXISTS orders (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            workspace_id INT UNSIGNED NOT NULL,
            order_number VARCHAR(40) NOT NULL,
            contact_id INT UNSIGNED NOT NULL,
            conversation_id INT UNSIGNED NULL,
            broadcast_id INT UNSIGNED NULL,
            items_json MEDIUMTEXT NOT NULL,
            subtotal DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            shipping_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            total DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            currency VARCHAR(10) NOT NULL DEFAULT 'INR',
            customer_name VARCHAR(150) NULL,
            shipping_address TEXT NULL,
            pincode VARCHAR(20) NULL,
            landmark VARCHAR(190) NULL,
            payment_method VARCHAR(20) NOT NULL DEFAULT 'razorpay',
            payment_status VARCHAR(20) NOT NULL DEFAULT 'pending',
            order_status VARCHAR(20) NOT NULL DEFAULT 'new',
            razorpay_plink_id VARCHAR(60) NULL,
            razorpay_short_url VARCHAR(255) NULL,
            razorpay_payment_id VARCHAR(60) NULL,
            ad_source_id VARCHAR(60) NULL,
            ctwa_clid VARCHAR(255) NULL,
            sheets_synced_at DATETIME NULL,
            capi_sent_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_ws_ordnum (workspace_id, order_number),
            KEY (workspace_id, created_at),
            KEY (razorpay_plink_id),
            CONSTRAINT fk_ord_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
            CONSTRAINT fk_ord_ct FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'wa_flows' => "CREATE TABLE IF NOT EXISTS wa_flows (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            workspace_id INT UNSIGNED NOT NULL,
            wa_account_id INT UNSIGNED NULL,
            name VARCHAR(120) NOT NULL,
            kind VARCHAR(30) NOT NULL DEFAULT 'custom',
            meta_flow_id VARCHAR(60) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'draft',
            flow_json MEDIUMTEXT NOT NULL,
            field_map_json TEXT NULL,
            cta_text VARCHAR(30) NOT NULL DEFAULT 'Open form',
            body_text VARCHAR(500) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY (workspace_id),
            CONSTRAINT fk_wf_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'workflows' => "CREATE TABLE IF NOT EXISTS workflows (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            workspace_id INT UNSIGNED NOT NULL,
            name VARCHAR(150) NOT NULL,
            kind VARCHAR(40) NOT NULL DEFAULT 'general',
            trigger_type VARCHAR(30) NOT NULL DEFAULT 'keyword',
            trigger_value VARCHAR(255) NULL,
            draft_steps_json MEDIUMTEXT NOT NULL,
            published_version INT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'draft',
            test_phone VARCHAR(32) NULL,
            entries_count INT UNSIGNED NOT NULL DEFAULT 0,
            completions_count INT UNSIGNED NOT NULL DEFAULT 0,
            handoffs_count INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY (workspace_id, status),
            CONSTRAINT fk_wfl_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'workflow_versions' => "CREATE TABLE IF NOT EXISTS workflow_versions (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            workflow_id INT UNSIGNED NOT NULL,
            version INT UNSIGNED NOT NULL,
            steps_json MEDIUMTEXT NOT NULL,
            published_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_wf_ver (workflow_id, version),
            CONSTRAINT fk_wfv_wf FOREIGN KEY (workflow_id) REFERENCES workflows(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'workflow_runs' => "CREATE TABLE IF NOT EXISTS workflow_runs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            workspace_id INT UNSIGNED NOT NULL,
            workflow_id INT UNSIGNED NOT NULL,
            version INT UNSIGNED NOT NULL DEFAULT 0,
            contact_id INT UNSIGNED NOT NULL,
            conversation_id INT UNSIGNED NOT NULL,
            current_step_id VARCHAR(60) NULL,
            state_json MEDIUMTEXT NULL,
            reprompt_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'running',
            resume_at DATETIME NULL,
            reminded_2h_at DATETIME NULL,
            reminded_24h_at DATETIME NULL,
            started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            finished_at DATETIME NULL,
            KEY idx_wr_conv (conversation_id, status),
            KEY idx_wr_timer (status, resume_at),
            KEY idx_wr_wf (workflow_id, status),
            CONSTRAINT fk_wr_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
            CONSTRAINT fk_wr_wf FOREIGN KEY (workflow_id) REFERENCES workflows(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'workflow_step_stats' => "CREATE TABLE IF NOT EXISTS workflow_step_stats (
            workflow_id INT UNSIGNED NOT NULL,
            step_id VARCHAR(60) NOT NULL,
            entered INT UNSIGNED NOT NULL DEFAULT 0,
            completed INT UNSIGNED NOT NULL DEFAULT 0,
            dropped INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (workflow_id, step_id),
            CONSTRAINT fk_wss_wf FOREIGN KEY (workflow_id) REFERENCES workflows(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'automations' => "CREATE TABLE IF NOT EXISTS automations (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            workspace_id INT UNSIGNED NOT NULL,
            name VARCHAR(150) NOT NULL,
            trigger_type VARCHAR(40) NOT NULL,
            trigger_config_json TEXT NULL,
            conditions_json TEXT NULL,
            action_type VARCHAR(40) NOT NULL,
            action_config_json TEXT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            runs_count INT UNSIGNED NOT NULL DEFAULT 0,
            last_run_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY (workspace_id, is_active, trigger_type),
            CONSTRAINT fk_auto_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'automation_logs' => "CREATE TABLE IF NOT EXISTS automation_logs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            workspace_id INT UNSIGNED NOT NULL,
            automation_id INT UNSIGNED NULL,
            contact_id INT UNSIGNED NULL,
            trigger_type VARCHAR(40) NOT NULL,
            result VARCHAR(20) NOT NULL,
            detail VARCHAR(500) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY (workspace_id, id),
            KEY (contact_id, created_at),
            CONSTRAINT fk_alog_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        'ad_sources_cache' => "CREATE TABLE IF NOT EXISTS ad_sources_cache (
            workspace_id INT UNSIGNED NOT NULL,
            ad_source_id VARCHAR(60) NOT NULL,
            ad_name VARCHAR(190) NULL,
            adset_id VARCHAR(60) NULL,
            adset_name VARCHAR(190) NULL,
            campaign_id VARCHAR(60) NULL,
            campaign_name VARCHAR(190) NULL,
            fetched_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (workspace_id, ad_source_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];

    foreach ($tables as $name => $sql) {
        if (!$hasTable($name)) {
            db()->exec($sql);
            $log[] = "Created table $name";
        }
    }

    // Columns on tables that the loop above may have only just created
    $lateCols = [
        ['workspace_integrations', 'marketio_url', 'VARCHAR(255) NULL'],
        ['workspace_integrations', 'marketio_key_enc', 'TEXT NULL'],
        ['workspace_integrations', 'marketio_client_id', 'VARCHAR(128) NULL'],
        ['workspace_integrations', 'marketio_enabled', 'TINYINT(1) NOT NULL DEFAULT 0'],
        ['workspace_integrations', 'marketio_since', 'DATETIME NULL'],
        ['workspace_integrations', 'marketio_last_ok_at', 'DATETIME NULL'],
        ['workspace_integrations', 'marketio_last_error', 'VARCHAR(500) NULL'],
        ['workspace_integrations', 'marketio_retry_at', 'DATETIME NULL'],
        ['workspace_integrations', 'marketio_fail_count', 'INT NOT NULL DEFAULT 0'],
    ];
    foreach ($lateCols as [$t, $c, $def]) {
        if ($hasTable($t) && !$hasCol($t, $c)) {
            db()->exec("ALTER TABLE `$t` ADD COLUMN `$c` $def");
            $log[] = "Added $t.$c";
        }
    }

    // Seed default India INR WhatsApp Cloud API rate card (editable by admin)
    if (!(int)val('SELECT COUNT(*) FROM rate_cards WHERE country = ?', ['IN'])) {
        q("INSERT INTO rate_cards (country, currency, marketing_rate, utility_rate, authentication_rate, service_rate, free_service_monthly)
           VALUES ('IN', 'INR', 0.8800, 0.1250, 0.1250, 0.3000, 1000)");
        $log[] = 'Seeded India (INR) rate card';
    }

    return $log;
}
