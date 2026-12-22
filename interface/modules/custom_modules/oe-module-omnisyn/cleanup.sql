-- Removes everything the OmniSyn module installed.
DROP TABLE IF EXISTS `omnisyn_settings`;
DROP TABLE IF EXISTS `omnisyn_outbox`;
DROP TABLE IF EXISTS `omnisyn_circuit`;
DROP TABLE IF EXISTS `omnisyn_patient_sync`;
DROP TABLE IF EXISTS `omnisyn_encounter_panel`;
DELETE FROM `background_services` WHERE `name` = 'OmniSynOutbox';
