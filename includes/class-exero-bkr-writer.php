<?php
/**
 * Writes a .exero file straight to the browser, without touching the disk.
 *
 * @package ExeroBKR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Streaming writer.
 */
class Exero_BKR_Writer {

	const CHUNK = 524288;

	/**
	 * Bytes sent.
	 *
	 * @var int
	 */
	private $sent = 0;

	/**
	 * Entries written.
	 *
	 * @var int
	 */
	private $entries = 0;

	/**
	 * Sends bytes.
	 *
	 * @param string $data Data.
	 */
	public function send( $data ) {
		$length = strlen( $data );
		if ( 0 === $length ) {
			return;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary data of a file download (Content-Type: application/octet-stream), not HTML.
		echo $data;
		$this->sent += $length;
		if ( $this->sent % ( self::CHUNK * 4 ) < $length ) {
			flush();
		}
	}

	/**
	 * Bytes sent.
	 *
	 * @return int
	 */
	public function sent() {
		return $this->sent;
	}

	/**
	 * File header.
	 */
	public function begin() {
		$this->send( Exero_BKR_Format::file_header() );
	}

	/**
	 * Entry whose data is in memory.
	 *
	 * @param string $type Type.
	 * @param string $path Path.
	 * @param string $data Data.
	 * @param int    $flags Flags.
	 */
	public function add_string( $type, $path, $data, $flags = 0 ) {
		$this->send( Exero_BKR_Format::entry_header( $type, $flags, $path, strlen( $data ), time() ) );
		$this->send( $data );
		$this->send( pack( 'N', crc32( $data ) ) );
		++$this->entries;
	}

	/**
	 * Entry read from an open stream (exactly $size bytes).
	 *
	 * @param string   $type   Type.
	 * @param string   $path   Path.
	 * @param resource $handle Stream at its start.
	 * @param int      $size   Size.
	 * @param int      $mtime  Modified time.
	 * @param int      $flags  Flags.
	 */
	public function add_stream( $type, $path, $handle, $size, $mtime, $flags = 0 ) {
		$this->send( Exero_BKR_Format::entry_header( $type, $flags, $path, $size, $mtime ) );
		$this->send( $this->copy_exactly( $handle, $size ) );
		++$this->entries;
	}

	/**
	 * File from disk. The size measured when the list was built is kept even
	 * if the file changed since, so the archive and the download size stay valid.
	 *
	 * @param string $path     Path inside the backup.
	 * @param string $absolute Path on disk.
	 * @param int    $size     Size.
	 * @param int    $mtime    Modified time.
	 */
	public function add_file( $path, $absolute, $size, $mtime ) {
		$this->send( Exero_BKR_Format::entry_header( Exero_BKR_Format::T_FILE, 0, $path, $size, $mtime ) );
		// A file deleted since the list was built is padded with zeros.
		$handle = Exero_BKR_IO::open( $absolute, 'rb' );
		if ( $handle ) {
			$crc = $this->copy_exactly( $handle, $size );
			Exero_BKR_IO::close( $handle );
		} else {
			$hash = hash_init( 'crc32b' );
			$this->pad( $size, $hash );
			$crc = pack( 'H*', hash_final( $hash ) );
		}
		$this->send( $crc );
		++$this->entries;
	}

	/**
	 * End entry.
	 */
	public function finish() {
		$this->send( Exero_BKR_Format::entry_header( Exero_BKR_Format::T_END, 0, '', $this->entries, 0 ) );
		$this->send( pack( 'N', 0 ) );
	}

	/**
	 * Copies exactly $size bytes, padding with zeros if the stream ends early.
	 *
	 * @param resource $handle Stream.
	 * @param int      $size   Bytes.
	 * @return string CRC32 of what was sent (4 bytes, big-endian).
	 */
	private function copy_exactly( $handle, $size ) {
		$hash = hash_init( 'crc32b' );
		$left = $size;
		while ( $left > 0 && ! feof( $handle ) ) {
			$chunk = Exero_BKR_IO::read( $handle, min( self::CHUNK, $left ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			hash_update( $hash, $chunk );
			$this->send( $chunk );
			$left -= strlen( $chunk );
			if ( connection_aborted() ) {
				exit;
			}
		}
		$this->pad( $left, $hash );
		return pack( 'H*', hash_final( $hash ) );
	}

	/**
	 * Sends zero bytes.
	 *
	 * @param int             $bytes Bytes.
	 * @param resource|object $hash  Hash context.
	 */
	private function pad( $bytes, $hash ) {
		while ( $bytes > 0 ) {
			$step  = min( self::CHUNK, $bytes );
			$zeros = str_repeat( "\0", $step );
			hash_update( $hash, $zeros );
			$this->send( $zeros );
			$bytes -= $step;
		}
	}
}
