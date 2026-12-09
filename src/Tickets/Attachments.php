<?php
/**
 * Ticket attachments: validation, private storage and metadata.
 *
 * Files are stored outside the media library in `uploads/support-captain-private/<ticket>/` under a
 * random name without extension, so a web server never executes them and the URL cannot be
 * guessed. The folder also gets deny rules for Apache/IIS. Downloads go through
 * Frontend\FileDownload, which checks access like the ticket itself. Hosts can move the folder
 * outside the web root with the filter `support_captain_attachment_dir_v1`.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Tickets;

use SupportCaptain\Settings\Settings;
use SupportCaptain\Support\Clock;

final class Attachments {

	/** Never accepted, whatever the settings say. */
	private const BLOCKED_EXT = array( 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'cgi', 'pl', 'py', 'sh', 'exe', 'com', 'bat', 'cmd', 'msi', 'js', 'mjs', 'html', 'htm', 'xhtml', 'shtml', 'svg', 'svgz', 'xml', 'htaccess', 'swf', 'jar' );

	/** Shown inline in the browser; everything else is a download. */
	private const INLINE_MIME = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );

	public function __construct( private AttachmentRepository $repo ) {}

	public function enabled(): bool {
		return Settings::bool( 'attachments_enabled' );
	}

	public function allowed_for_guests(): bool {
		return $this->enabled() && Settings::bool( 'attachments_guests' );
	}

	/** Maximum size of one file in bytes (setting, capped by the server limit). */
	public function max_bytes(): int {
		$bytes = Settings::int( 'attachment_max_mb' ) * MB_IN_BYTES;
		$php   = (int) wp_max_upload_size();
		return $php > 0 ? min( $bytes, $php ) : $bytes;
	}

	public function max_files(): int {
		return Settings::int( 'attachment_max_files' );
	}

	/**
	 * Allowed extensions => MIME types (setting ∩ WordPress' allowed types, minus the block list).
	 *
	 * @return array<string,string>
	 */
	public function allowed_types(): array {
		$wanted = array_filter( array_map( 'trim', explode( ',', strtolower( Settings::string( 'attachment_types' ) ) ) ) );
		$out    = array();
		foreach ( wp_get_mime_types() as $exts => $mime ) {
			foreach ( explode( '|', $exts ) as $ext ) {
				if ( in_array( $ext, $wanted, true ) && ! in_array( $ext, self::BLOCKED_EXT, true ) ) {
					$out[ $ext ] = $mime;
				}
			}
		}
		/**
		 * Allowed attachment types: extension => MIME type. Blocked types are removed afterwards.
		 *
		 * @param array<string,string> $types
		 */
		$out = (array) apply_filters( 'support_captain_attachment_types_v1', $out );
		return array_diff_key( $out, array_flip( self::BLOCKED_EXT ) );
	}

	/** For the accept attribute of file inputs. */
	public function accept_attribute(): string {
		return implode( ',', array_map( static fn( string $ext ): string => '.' . $ext, array_keys( $this->allowed_types() ) ) );
	}

	/**
	 * Turns one entry of $_FILES (single or multiple) into a list. Only name, tmp_name, size and
	 * error are taken over, so request data can never mark a file as trusted.
	 *
	 * @param mixed $entry $_FILES['field'] or a REST file param.
	 * @return array<int,array{name:string,tmp_name:string,size:int,error:int}>
	 */
	public static function normalize( mixed $entry ): array {
		if ( ! is_array( $entry ) || ! isset( $entry['name'] ) ) {
			return array();
		}
		$list = array();
		if ( is_array( $entry['name'] ) ) {
			foreach ( array_keys( $entry['name'] ) as $i ) {
				$list[] = array(
					'name'     => (string) ( $entry['name'][ $i ] ?? '' ),
					'tmp_name' => (string) ( $entry['tmp_name'][ $i ] ?? '' ),
					'size'     => (int) ( $entry['size'][ $i ] ?? 0 ),
					'error'    => (int) ( $entry['error'][ $i ] ?? UPLOAD_ERR_NO_FILE ),
				);
			}
		} else {
			$list[] = array(
				'name'     => (string) $entry['name'],
				'tmp_name' => (string) ( $entry['tmp_name'] ?? '' ),
				'size'     => (int) ( $entry['size'] ?? 0 ),
				'error'    => (int) ( $entry['error'] ?? UPLOAD_ERR_NO_FILE ),
			);
		}
		return array_values( array_filter( $list, static fn( array $f ): bool => UPLOAD_ERR_NO_FILE !== $f['error'] ) );
	}

	/**
	 * Checks files before a ticket or reply is saved.
	 *
	 * Entries come from normalize() (HTTP uploads) or from PHP code with `path` (a local file the
	 * calling code vouches for, e.g. an importer).
	 *
	 * @param array<int,array<string,mixed>> $files
	 * @return array<int,array{name:string,source:string,uploaded:bool,size:int,mime:string}>|\WP_Error
	 */
	public function validate( array $files, bool $guest ): array|\WP_Error {
		if ( array() === $files ) {
			return array();
		}
		if ( ! $this->enabled() || ( $guest && ! $this->allowed_for_guests() ) ) {
			return new \WP_Error( 'attachments_disabled', __( 'File attachments are not allowed here.', 'support-captain' ) );
		}
		if ( count( $files ) > $this->max_files() ) {
			/* translators: %d: number of files */
			return new \WP_Error( 'too_many_files', sprintf( _n( 'You can attach at most %d file.', 'You can attach at most %d files.', $this->max_files(), 'support-captain' ), $this->max_files() ) );
		}
		$types = $this->allowed_types();
		$max   = $this->max_bytes();
		$out   = array();
		foreach ( $files as $file ) {
			$name = sanitize_file_name( wp_basename( (string) ( $file['name'] ?? '' ) ) );
			if ( isset( $file['path'] ) ) {
				$source   = (string) $file['path'];
				$uploaded = false;
				if ( ! is_file( $source ) || ! is_readable( $source ) ) {
					return new \WP_Error( 'upload_failed', __( 'A file could not be read.', 'support-captain' ) );
				}
				if ( '' === $name ) {
					$name = sanitize_file_name( wp_basename( $source ) );
				}
			} else {
				$source   = (string) ( $file['tmp_name'] ?? '' );
				$uploaded = true;
				if ( UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( $source ) ) {
					/* translators: %s: file name */
					return new \WP_Error( 'upload_failed', sprintf( __( 'The file %s could not be uploaded.', 'support-captain' ), $name ) );
				}
			}
			$size = (int) filesize( $source );
			if ( $size <= 0 || $size > $max ) {
				/* translators: 1: file name, 2: maximum size such as "5 MB" */
				return new \WP_Error( 'file_too_large', sprintf( __( 'The file %1$s is empty or larger than %2$s.', 'support-captain' ), $name, size_format( $max ) ) );
			}
			$check = wp_check_filetype_and_ext( $source, $name, $types );
			$ext   = (string) ( $check['ext'] ?? '' );
			$mime  = (string) ( $check['type'] ?? '' );
			if ( '' === $ext || '' === $mime || ! isset( $types[ $ext ] ) ) {
				/* translators: %s: file name */
				return new \WP_Error( 'file_type', sprintf( __( 'The file type of %s is not allowed.', 'support-captain' ), $name ) );
			}
			if ( ! empty( $check['proper_filename'] ) ) {
				$name = (string) $check['proper_filename'];
			}
			$out[] = array(
				'name'     => mb_substr( $name, 0, 190 ),
				'source'   => $source,
				'uploaded' => $uploaded,
				'size'     => $size,
				'mime'     => $mime,
			);
		}
		return $out;
	}

	/**
	 * Same rules as validate(), but one bad file does not reject the others: files that fail are
	 * left out, and at most the allowed number is taken (e-mail import, Form Captain uploads).
	 *
	 * @param array<int,array<string,mixed>> $files Local files (`name`, `path`) or normalized uploads.
	 * @return array<int,array<string,mixed>> The input entries that pass, in their order.
	 */
	public function filter_valid( array $files, bool $guest ): array {
		$valid = array();
		foreach ( $files as $file ) {
			if ( count( $valid ) >= $this->max_files() ) {
				break;
			}
			if ( ! is_array( $file ) ) {
				continue;
			}
			$checked = $this->validate( array( $file ), $guest );
			if ( is_array( $checked ) && isset( $checked[0] ) ) {
				$valid[] = $file;
			}
		}
		return $valid;
	}

	/**
	 * Moves validated files into the private folder.
	 *
	 * @param array<int,array{name:string,source:string,uploaded:bool,size:int,mime:string}> $files From validate().
	 * @return int[] Attachment IDs.
	 */
	public function store( int $ticket_id, int $message_id, array $files ): array {
		if ( array() === $files ) {
			return array();
		}
		$dir = $this->ticket_dir( $ticket_id, true );
		if ( '' === $dir ) {
			return array();
		}
		$ids = array();
		foreach ( $files as $file ) {
			$stored = bin2hex( random_bytes( 16 ) );
			$target = $dir . $stored;
			$ok     = $file['uploaded'] ? move_uploaded_file( $file['source'], $target ) : copy( $file['source'], $target );
			if ( ! $ok ) {
				continue;
			}
			chmod( $target, 0640 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			$id = $this->repo->insert(
				array(
					'ticket_id'   => $ticket_id,
					'message_id'  => $message_id,
					'file_name'   => $file['name'],
					'stored_name' => $stored,
					'mime'        => $file['mime'],
					'size'        => $file['size'],
					'created_gmt' => Clock::now(),
				)
			);
			if ( $id ) {
				$ids[] = $id;
			} else {
				wp_delete_file( $target );
			}
		}
		return $ids;
	}

	/** @return array<string,mixed>|null */
	public function find( int $id ): ?array {
		return $this->repo->find( $id );
	}

	/** Absolute path of a stored file ('' if missing). */
	public function path( array $row ): string {
		$stored = (string) ( $row['stored_name'] ?? '' );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $stored ) ) {
			return '';
		}
		$file = $this->ticket_dir( (int) $row['ticket_id'], false ) . $stored;
		return is_file( $file ) ? $file : '';
	}

	public function is_inline( string $mime ): bool {
		return in_array( $mime, self::INLINE_MIME, true );
	}

	/**
	 * Attachments of a ticket grouped by message ID.
	 *
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	public function by_message( int $ticket_id ): array {
		$out = array();
		foreach ( $this->repo->for_ticket( $ticket_id ) as $row ) {
			$out[ (int) $row['message_id'] ][] = $this->dto( $row );
		}
		return $out;
	}

	/** @return array<int,array<string,mixed>> */
	public function for_message( int $message_id ): array {
		return array_map( array( $this, 'dto' ), $this->repo->for_message( $message_id ) );
	}

	/** @return array<int,array<string,mixed>> Raw rows. */
	public function rows_for_ticket( int $ticket_id ): array {
		return $this->repo->for_ticket( $ticket_id );
	}

	/** Deletes the files and rows of a ticket. */
	public function delete_for_ticket( int $ticket_id ): void {
		foreach ( $this->repo->for_ticket( $ticket_id ) as $row ) {
			$this->delete_row( $row );
		}
		$dir = $this->ticket_dir( $ticket_id, false );
		if ( is_dir( $dir ) ) {
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- only succeeds when empty.
		}
	}

	/** Deletes the files of messages written by the customer (privacy erasure). */
	public function delete_for_messages( array $message_ids ): int {
		$ids   = array_map( 'intval', $message_ids );
		$count = 0;
		foreach ( $ids as $message_id ) {
			foreach ( $this->repo->for_message( $message_id ) as $row ) {
				$this->delete_row( $row );
				++$count;
			}
		}
		return $count;
	}

	private function delete_row( array $row ): void {
		$file = $this->path( $row );
		if ( '' !== $file ) {
			wp_delete_file( $file );
		}
		$this->repo->delete( (int) $row['id'] );
	}

	/**
	 * Public shape of an attachment (contract v1). The URL carries no key: guests append
	 * `sc_key=<magic link key>`.
	 *
	 * @param array<string,mixed> $row
	 * @return array{id:int,name:string,size:int,mime:string,url:string}
	 */
	public function dto( array $row ): array {
		$id = (int) ( $row['id'] ?? 0 );
		return array(
			'id'   => $id,
			'name' => (string) ( $row['file_name'] ?? '' ),
			'size' => (int) ( $row['size'] ?? 0 ),
			'mime' => (string) ( $row['mime'] ?? '' ),
			'url'  => self::url( $id ),
		);
	}

	public static function url( int $id, string $key = '' ): string {
		$args = array( 'sc_file' => $id );
		if ( '' !== $key ) {
			$args['sc_key'] = $key;
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	/** Private base folder with deny rules. */
	public function base_dir( bool $create ): string {
		$uploads = wp_upload_dir( null, false );
		$base    = trailingslashit( (string) $uploads['basedir'] ) . 'support-captain-private/';
		/**
		 * Folder for attachments. Point it outside the web root if the host allows it.
		 *
		 * @param string $base Absolute path with trailing slash.
		 */
		$base = trailingslashit( (string) apply_filters( 'support_captain_attachment_dir_v1', $base ) );
		if ( $create && ! is_dir( $base ) ) {
			if ( ! wp_mkdir_p( $base ) ) {
				return '';
			}
		}
		if ( $create ) {
			$this->protect( $base );
		}
		return $base;
	}

	private function ticket_dir( int $ticket_id, bool $create ): string {
		$base = $this->base_dir( $create );
		if ( '' === $base ) {
			return '';
		}
		$dir = $base . $ticket_id . '/';
		if ( $create && ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		return $dir;
	}

	private function protect( string $dir ): void {
		$files = array(
			'.htaccess'  => "# Support Captain: private attachments.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $dir . $name ) ) {
				file_put_contents( $dir . $name, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}
}
