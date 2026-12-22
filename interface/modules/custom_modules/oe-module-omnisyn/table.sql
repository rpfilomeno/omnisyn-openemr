-- OmniSyn module tables. Every statement is guarded so the script is safe to re-run.
-- No PHI is stored in any of these tables.

#IfNotTable omnisyn_settings
CREATE TABLE `omnisyn_settings` (
    `setting_key`   varchar(64) NOT NULL,
    `setting_value` text,
    `is_encrypted`  tinyint(1) NOT NULL DEFAULT '0',
    PRIMARY KEY (`setting_key`)
) ENGINE = InnoDB;
#EndIf

#IfNotTable omnisyn_outbox
CREATE TABLE `omnisyn_outbox` (
    `id`               bigint(20) NOT NULL AUTO_INCREMENT,
    `encounter_ref`    varchar(64) NOT NULL,
    `reason`           varchar(32) NOT NULL,
    `occurred_at`      varchar(40) NOT NULL,
    `idempotency_key`  varchar(128) NOT NULL,
    `actor_user_id`    varchar(64) NOT NULL,
    `actor_role`       varchar(32) NOT NULL,
    `facility_token`   varchar(64) NOT NULL,
    `attempts`         int(11) NOT NULL DEFAULT '0',
    `next_attempt_at`  datetime NOT NULL,
    `last_http_status` int(11) DEFAULT NULL,
    `recorded_at`      datetime DEFAULT NULL,
    `created_at`       datetime NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `idempotency_key` (`idempotency_key`),
    KEY `due` (`recorded_at`, `next_attempt_at`)
) ENGINE = InnoDB;
#EndIf

#IfNotTable omnisyn_circuit
CREATE TABLE `omnisyn_circuit` (
    `id`                   int(11) NOT NULL,
    `state`                varchar(16) NOT NULL DEFAULT 'CLOSED',
    `consecutive_failures` int(11) NOT NULL DEFAULT '0',
    `opened_at`            bigint(20) DEFAULT NULL,
    `probe_started_at`     bigint(20) DEFAULT NULL,
    PRIMARY KEY (`id`)
) ENGINE = InnoDB;
#EndIf

#IfMissingColumn omnisyn_circuit probe_token
ALTER TABLE `omnisyn_circuit` ADD `probe_token` varchar(64) DEFAULT NULL;
#EndIf

#IfNotTable omnisyn_patient_sync
CREATE TABLE `omnisyn_patient_sync` (
    `pid`           bigint(20) NOT NULL,
    `patient_token` varchar(64) NOT NULL,
    `attrs_hash`    varchar(64) NOT NULL,
    `synced_at`     datetime NOT NULL,
    PRIMARY KEY (`pid`)
) ENGINE = InnoDB;
#EndIf

#IfNotTable omnisyn_encounter_panel
CREATE TABLE `omnisyn_encounter_panel` (
    `id`           bigint(20) NOT NULL AUTO_INCREMENT COMMENT 'Surrogate key',
    `pid`          bigint(20) NOT NULL COMMENT 'Patient id, patient_data.pid',
    `encounter`    bigint(20) NOT NULL COMMENT 'Encounter number, form_encounter.encounter',
    `claim_type`   varchar(32) DEFAULT NULL COMMENT 'Claim type of the last completed check, one of the known claim types',
    `care_setting` varchar(32) DEFAULT NULL COMMENT 'Care setting of the last completed check, one of the known care settings',
    `updated_by`   varchar(64) NOT NULL COMMENT 'Acting user id of the last completed check',
    `updated_at`   datetime NOT NULL COMMENT 'When the last completed check ran',
    PRIMARY KEY (`id`),
    UNIQUE KEY `pid_encounter` (`pid`, `encounter`)
) ENGINE = InnoDB COMMENT = 'OmniSyn claim type and care setting last checked per encounter';
#EndIf

#IfNotRow background_services name OmniSynOutbox
INSERT INTO `background_services` (`name`, `title`, `active`, `running`, `next_run`, `execute_interval`, `function`, `require_once`, `sort_order`) VALUES ('OmniSynOutbox', 'OmniSyn skipped check events', '0', '0', current_timestamp(), '5', 'OpenEMR\\Modules\\OmniSyn\\run_outbox_task', '/interface/modules/custom_modules/oe-module-omnisyn/scripts/outbox_task.php', '100');
#EndIf

-- Installs that hold the row written with the old handler name get the new one. Only the handler columns change,
-- so the active flag, interval and schedule stay; a second run matches no row.
UPDATE `background_services` SET `function` = 'OpenEMR\\Modules\\OmniSyn\\run_outbox_task', `require_once` = '/interface/modules/custom_modules/oe-module-omnisyn/scripts/outbox_task.php' WHERE `name` = 'OmniSynOutbox' AND `function` <> 'OpenEMR\\Modules\\OmniSyn\\run_outbox_task';
