-- Multiserver: API credentials the master hands to the other web servers (see provision.inc.php).
-- Not install_master.sql: ISPConfig 3.3.2 grants its database user no CREATE, so the
-- installer creates the table with the MySQL root credentials, see provision.inc.php.
-- Kept on uninstall like config and remote user; "cli.php purge" drops it.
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
