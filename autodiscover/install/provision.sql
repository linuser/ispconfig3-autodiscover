-- Multiserver: API credentials the master hands to the other web servers (see provision.inc.php).
-- Not install_master.sql: ISPConfig 3.3.2 grants its database user no CREATE, so the
-- installer creates the table with the MySQL root credentials, see provision.inc.php.
-- Kept on uninstall like config and remote user; "cli.php purge" drops it.
-- The other servers never touch the table itself: they get rights on the view below,
-- which shows each server account (ispcsrv<id>) only its own row and, with CHECK OPTION,
-- lets it change only that row. One statement per line block, separated by ";".
CREATE TABLE IF NOT EXISTS `autodiscover_provision` (
  `server_id` int(11) unsigned NOT NULL,
  `api_url` varchar(255) NOT NULL DEFAULT '',
  `api_user` varchar(64) NOT NULL DEFAULT '',
  `api_password` varchar(64) NOT NULL DEFAULT '',
  `api_ca` text,
  `created` int(11) unsigned NOT NULL DEFAULT 0,
  `picked_up` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`server_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE OR REPLACE SQL SECURITY DEFINER VIEW `autodiscover_provision_own` AS
  SELECT `server_id`, `api_url`, `api_user`, `api_password`, `api_ca`, `created`, `picked_up`
  FROM `autodiscover_provision`
  WHERE `server_id` = CAST(SUBSTRING(SUBSTRING_INDEX(USER(), '@', 1), 8) AS UNSIGNED)
  WITH CHECK OPTION;
