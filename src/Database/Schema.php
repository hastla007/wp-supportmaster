<?php
/**
 * Table definitions (spec: docs/spec/datenmodell.md).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Database;

final class Schema {

	/**
	 * CREATE TABLE statements for dbDelta() for the current schema version (2: attachments).
	 *
	 * @return array<string,string> table => sql
	 */
	public static function definitions(): array {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		$t = static fn( string $n ): string => Tables::name( $n );

		return array(
			Tables::TICKETS     => "CREATE TABLE {$t(Tables::TICKETS)} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  subject varchar(190) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'open',
  priority varchar(20) NOT NULL DEFAULT 'normal',
  department varchar(60) DEFAULT NULL,
  customer_user_id bigint(20) unsigned DEFAULT NULL,
  customer_email varchar(190) NOT NULL,
  customer_name varchar(190) NOT NULL DEFAULT '',
  assignee_id bigint(20) unsigned DEFAULT NULL,
  access_nonce char(32) NOT NULL,
  source varchar(20) NOT NULL DEFAULT 'portal',
  source_ref varchar(190) DEFAULT NULL,
  form_id bigint(20) unsigned DEFAULT NULL,
  entry_id bigint(20) unsigned DEFAULT NULL,
  last_reply_by varchar(20) NOT NULL DEFAULT 'customer',
  created_gmt datetime NOT NULL,
  updated_gmt datetime NOT NULL,
  last_reply_gmt datetime NOT NULL,
  closed_gmt datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY source_ref (source_ref),
  KEY status_updated (status,updated_gmt),
  KEY customer_user (customer_user_id),
  KEY customer_email (customer_email),
  KEY assignee (assignee_id),
  KEY entry (entry_id)
) ENGINE=InnoDB $c;",
			Tables::MESSAGES    => "CREATE TABLE {$t(Tables::MESSAGES)} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ticket_id bigint(20) unsigned NOT NULL,
  author_type varchar(20) NOT NULL DEFAULT 'customer',
  author_id bigint(20) unsigned DEFAULT NULL,
  author_name varchar(190) NOT NULL DEFAULT '',
  body longtext NOT NULL,
  is_internal tinyint(1) unsigned NOT NULL DEFAULT 0,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY ticket_created (ticket_id,created_gmt)
) ENGINE=InnoDB $c;",
			Tables::META        => "CREATE TABLE {$t(Tables::META)} (
  meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  sc_ticket_id bigint(20) unsigned NOT NULL DEFAULT 0,
  meta_key varchar(255) DEFAULT NULL,
  meta_value longtext,
  PRIMARY KEY  (meta_id),
  KEY sc_ticket_id (sc_ticket_id),
  KEY meta_key (meta_key(191))
) ENGINE=InnoDB $c;",
			Tables::ATTACHMENTS => "CREATE TABLE {$t(Tables::ATTACHMENTS)} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ticket_id bigint(20) unsigned NOT NULL,
  message_id bigint(20) unsigned NOT NULL,
  file_name varchar(190) NOT NULL,
  stored_name varchar(190) NOT NULL,
  mime varchar(100) NOT NULL DEFAULT '',
  size bigint(20) unsigned NOT NULL DEFAULT 0,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY ticket (ticket_id),
  KEY message (message_id)
) ENGINE=InnoDB $c;",
		);
	}
}
