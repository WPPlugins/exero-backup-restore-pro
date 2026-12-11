<?php
/**
 * Database export into the .exero record format (gzip blocks).
 *
 * @package ExeroBKR
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Database exporter.
 */
class Exero_BKR_Database {

	/**
	 * Uncompressed size of a block before it is compressed.
	 */
	const BLOCK_BYTES = 1048576;

	/**
	 * Approximate memory used by one batch of rows.
	 */
	const BATCH_BYTES = 4194304;

	/**
	 * Output stream.
	 *
	 * @var resource
	 */
	private $out;

	/**
	 * Table prefix of this site.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Records waiting to be compressed.
	 *
	 * @var string
	 */
	private $buffer = '';

	/**
	 * Statistics.
	 *
	 * @var array
	 */
	private $stats = array(
		'tables' => 0,
		'rows'   => 0,
		'bytes'  => 0,
	);

	/**
	 * Constructor.
	 *
	 * @param resource $out Stream the blocks are written to.
	 */
	public function __construct( $out ) {
		global $wpdb;
		$this->out    = $out;
		$this->prefix = $wpdb->base_prefix;
	}

	/**
	 * Statistics: tables, rows and uncompressed bytes.
	 *
	 * @return array
	 */
	public function stats() {
		return $this->stats;
	}

	/**
	 * Tables of this site.
	 *
	 * @return string[]
	 */
	public function tables() {
		global $wpdb;
		$tables = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Backup: reads the live table list.
		$rows = $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N );
		foreach ( (array) $rows as $row ) {
			if ( empty( $row[0] ) || ( isset( $row[1] ) && 'BASE TABLE' !== strtoupper( $row[1] ) ) ) {
				continue;
			}
			// Temporary tables of an unfinished restore are never backed up.
			if ( preg_match( '/^ex[to][0-9a-f]{4}_/', $row[0] ) ) {
				continue;
			}
			if ( '' === $this->prefix || 0 === stripos( $row[0], $this->prefix ) ) {
				$tables[] = $row[0];
			}
		}
		return $tables;
	}

	/**
	 * Writes the whole database.
	 */
	public function export() {
		global $wpdb;
		foreach ( $this->tables() as $table ) {
			$this->export_table( $table );
			// With SAVEQUERIES on, a long export would keep every query in memory.
			$wpdb->queries = array();
		}
		$this->flush_block();
	}

	/**
	 * Writes one table.
	 *
	 * @param string $table Table.
	 */
	private function export_table( $table ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Backup: only reads the table structure, nothing is changed.
		$create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N );
		if ( empty( $create[1] ) ) {
			return;
		}
		$create = $create[1];
		$quoted = '`' . str_replace( '`', '``', $table ) . '`';
		$at     = strpos( $create, $quoted );
		if ( false === $at ) {
			return;
		}
		$create = substr_replace( $create, '`' . Exero_BKR_Format::TABLE_TOKEN . '`', $at, strlen( $quoted ) );
		$create = self::strip_foreign_keys( $create );

		// Columns in order, without generated ones (they cannot be inserted).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Backup: columns.
		$columns = (array) $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );
		$names   = array();
		$types   = array();
		$kinds   = '';
		foreach ( $columns as $column ) {
			if ( isset( $column['Extra'] ) && false !== stripos( $column['Extra'], 'GENERATED' ) ) {
				continue;
			}
			$type                      = isset( $column['Type'] ) ? (string) $column['Type'] : '';
			$names[]                   = $column['Field'];
			$types[ $column['Field'] ] = $type;
			// Text columns (t) are restored in the character set they were read with, bit
			// fields (n) as numbers and everything else (b) byte by byte.
			if ( preg_match( '/^(char|varchar|tinytext|text|mediumtext|longtext|enum|set|json)\b/i', $type ) ) {
				$kinds .= 't';
			} elseif ( preg_match( '/^bit\b/i', $type ) ) {
				$kinds .= 'n';
			} else {
				$kinds .= 'b';
			}
		}
		if ( ! $names ) {
			return;
		}

		$suffix   = '' === $this->prefix ? $table : substr( $table, strlen( $this->prefix ) );
		$lower    = strtolower( $suffix );
		if ( 'options' === $lower ) {
			$prefixed = array_search( 'option_name', $names, true );
		} elseif ( 'usermeta' === $lower ) {
			$prefixed = array_search( 'meta_key', $names, true );
		} else {
			$prefixed = false;
		}

		$record = 'T' . Exero_BKR_Format::pack_short( $suffix ) . Exero_BKR_Format::pack_long( $create ) . pack( 'n', count( $names ) );
		foreach ( $names as $name ) {
			$record .= Exero_BKR_Format::pack_short( $name );
		}
		$record .= Exero_BKR_Format::pack_short( $kinds );
		$record .= pack( 'n', false === $prefixed ? 0 : $prefixed + 1 );
		$this->add( $record );
		++$this->stats['tables'];

		$keys  = $this->primary_keys( $table );
		$batch = $this->batch_size( $table );

		if ( 1 === count( $keys ) && isset( $types[ $keys[0] ] ) ) {
			$this->rows_by_key( $table, $names, $keys[0], false !== stripos( $types[ $keys[0] ], 'int' ), $batch );
		} else {
			$this->rows_by_offset( $table, $names, $keys, $batch );
		}
	}

	/**
	 * Foreign keys would make the order of the tables matter: they are left out.
	 *
	 * @param string $create CREATE TABLE statement.
	 * @return string
	 */
	public static function strip_foreign_keys( $create ) {
		if ( false === stripos( $create, 'REFERENCES' ) ) {
			return $create;
		}
		$lines = array();
		foreach ( explode( "\n", $create ) as $line ) {
			if ( ! preg_match( '/^\s*CONSTRAINT\s.+\sREFERENCES\s/i', $line ) ) {
				$lines[] = $line;
			}
		}
		// The line before the closing parenthesis must not end with a comma.
		for ( $i = count( $lines ) - 1; $i > 0; $i-- ) {
			if ( 0 === strpos( ltrim( $lines[ $i ] ), ')' ) ) {
				$lines[ $i - 1 ] = rtrim( $lines[ $i - 1 ], ', ' );
				break;
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * Primary key columns.
	 *
	 * @param string $table Table.
	 * @return string[]
	 */
	private function primary_keys( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Backup: table keys.
		$rows = $wpdb->get_results( $wpdb->prepare( "SHOW KEYS FROM %i WHERE `Key_name` = 'PRIMARY'", $table ), ARRAY_A );
		$keys = array();
		foreach ( (array) $rows as $row ) {
			$keys[ (int) $row['Seq_in_index'] ] = $row['Column_name'];
		}
		ksort( $keys );
		return array_values( $keys );
	}

	/**
	 * Rows for the first query, from the table statistics.
	 *
	 * @param string $table Table.
	 * @return int
	 */
	private function batch_size( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Backup: table size.
		$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE `Name` = %s', $table ), ARRAY_A );
		$avg    = isset( $status['Avg_row_length'] ) ? (int) $status['Avg_row_length'] : 0;
		return $avg > 0 ? self::rows_for( $avg, 100 ) : 100;
	}

	/**
	 * Rows that fit in about 4 MB.
	 *
	 * @param int $avg Average row size.
	 * @param int $max Upper limit.
	 * @return int
	 */
	private static function rows_for( $avg, $max = 1000 ) {
		return max( 5, min( $max, (int) floor( self::BATCH_BYTES / max( 1, $avg ) ) ) );
	}

	/**
	 * Next batch size from the real size of the rows just read.
	 *
	 * @param array $rows Rows.
	 * @return int
	 */
	private static function adapt( $rows ) {
		$bytes = 0;
		foreach ( $rows as $row ) {
			foreach ( $row as $value ) {
				$bytes += null === $value ? 4 : strlen( $value );
			}
		}
		return self::rows_for( (int) ceil( $bytes / max( 1, count( $rows ) ) ) );
	}

	/**
	 * Table with a single-column primary key: continues after the last key.
	 *
	 * @param string   $table   Table.
	 * @param string[] $names   Columns to save, in order.
	 * @param string   $key     Key column.
	 * @param bool     $int_key Whether the key is an integer.
	 * @param int      $batch   Rows per query.
	 */
	private function rows_by_key( $table, $names, $key, $int_key, $batch ) {
		global $wpdb;
		$last = null;
		do {
			if ( null === $last ) {
				$sql = $wpdb->prepare( 'SELECT * FROM %i ORDER BY %i LIMIT %d', $table, $key, $batch );
			} elseif ( $int_key && preg_match( '/^-?[0-9]{1,18}$/', (string) $last ) ) {
				$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE %i > %d ORDER BY %i LIMIT %d', $table, $key, (int) $last, $key, $batch );
			} else {
				$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE %i > %s ORDER BY %i LIMIT %d', $table, $key, $last, $key, $batch );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Backup: reads every row; $sql is prepared just above.
			$rows = (array) $wpdb->get_results( $sql, ARRAY_A );
			foreach ( $rows as $row ) {
				$this->row( $row, $names );
				$last = $row[ $key ];
			}
			$count = count( $rows );
			$full  = ( $count === $batch );
			$wpdb->flush();
			if ( $count ) {
				$batch = self::adapt( $rows );
			}
			unset( $rows );
		} while ( $full && null !== $last );
	}

	/**
	 * Table read page by page (composite or missing primary key).
	 *
	 * @param string   $table Table.
	 * @param string[] $names Columns to save, in order.
	 * @param string[] $keys  Key columns (may be empty).
	 * @param int      $batch Rows per query.
	 */
	private function rows_by_offset( $table, $names, $keys, $batch ) {
		global $wpdb;
		/*
		 * A key has at most 16 columns in MySQL and MariaDB. The list is filled
		 * up to that number by repeating its last column (a repeated column does
		 * not change the order), so the query below is always the same text.
		 */
		$k      = $keys ? array_pad( array_slice( array_values( $keys ), 0, 16 ), 16, end( $keys ) ) : array();
		$offset = 0;
		do {
			if ( $k ) {
				$sql = $wpdb->prepare(
					'SELECT * FROM %i ORDER BY %i, %i, %i, %i, %i, %i, %i, %i, %i, %i, %i, %i, %i, %i, %i, %i LIMIT %d, %d',
					$table,
					$k[0],
					$k[1],
					$k[2],
					$k[3],
					$k[4],
					$k[5],
					$k[6],
					$k[7],
					$k[8],
					$k[9],
					$k[10],
					$k[11],
					$k[12],
					$k[13],
					$k[14],
					$k[15],
					$offset,
					$batch
				);
			} else {
				$sql = $wpdb->prepare( 'SELECT * FROM %i ORDER BY 1 LIMIT %d, %d', $table, $offset, $batch );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Backup: reads every row; $sql is prepared just above.
			$rows = (array) $wpdb->get_results( $sql, ARRAY_A );
			foreach ( $rows as $row ) {
				$this->row( $row, $names );
			}
			$count   = count( $rows );
			$full    = ( $count === $batch );
			$offset += $count;
			$wpdb->flush();
			if ( $count ) {
				$batch = self::adapt( $rows );
			}
			unset( $rows );
		} while ( $full );
	}

	/**
	 * Quotes an identifier.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function quote( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Adds one row record.
	 *
	 * @param array    $row   Row.
	 * @param string[] $names Columns to save, in order.
	 */
	private function row( $row, $names ) {
		$record = 'R';
		foreach ( $names as $name ) {
			$record .= Exero_BKR_Format::pack_value( isset( $row[ $name ] ) ? $row[ $name ] : null );
		}
		$this->add( $record );
		++$this->stats['rows'];
	}

	/**
	 * Adds a record to the current block.
	 *
	 * @param string $record Record.
	 */
	private function add( $record ) {
		$this->buffer         .= $record;
		$this->stats['bytes'] += strlen( $record );
		if ( strlen( $this->buffer ) >= self::BLOCK_BYTES ) {
			$this->flush_block();
		}
	}

	/**
	 * Compresses and writes the current block.
	 *
	 * @throws RuntimeException When the temporary stream cannot be written.
	 */
	private function flush_block() {
		if ( '' === $this->buffer ) {
			return;
		}
		$block        = gzencode( $this->buffer, 6 );
		$this->buffer = '';
		if ( ! Exero_BKR_IO::write( $this->out, pack( 'N', strlen( $block ) ) . $block ) ) {
			throw new RuntimeException( 'write' );
		}
	}
}
