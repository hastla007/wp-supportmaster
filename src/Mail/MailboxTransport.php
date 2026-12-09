<?php
/**
 * Access to one mailbox. The core ships the IMAP client (ImapClient); Support Captain Pro can
 * hand in other transports (OAuth for Gmail and Microsoft 365) through the filter
 * `support_captain_mail_transport_v1`. Methods return \WP_Error on failure.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Mail;

interface MailboxTransport {

	/** Connects, logs in and opens the folder. */
	public function open(): true|\WP_Error;

	/**
	 * IDs of unread messages, oldest first.
	 *
	 * @return int[]|\WP_Error
	 */
	public function unseen( int $limit ): array|\WP_Error;

	/** Size of a message in bytes (0 if unknown). */
	public function size( int $uid ): int;

	/** Raw RFC 5322 message without changing its flags. */
	public function fetch( int $uid ): string|\WP_Error;

	/** Marks a message as read. */
	public function mark_seen( int $uid ): true|\WP_Error;

	/** Moves a message into another folder (created by the user beforehand). */
	public function move( int $uid, string $folder ): true|\WP_Error;

	/** Logs out and closes the connection. */
	public function close(): void;
}
