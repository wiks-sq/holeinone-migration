<?php
/**
 * Fault injection for tests/e2e/interrupt.php. Loaded from wp-config.php
 * (WORDPRESS_CONFIG_EXTRA), before WordPress, so it survives every import.
 * Does nothing unless the file /tmp/holemi-fault exists. That file holds one
 * line "<regex>|<action>"; the first SQL query of an admin-ajax holemi_step
 * request that matches the regex triggers the action once, and the file is
 * deleted:
 *
 *   sleep:<s>     wait <s> seconds, then run the query (a slow step)
 *   die-before    end the request before the query runs (worker killed)
 *   die-after     run the query, then end the request (killed right after it)
 *   fail          the query is not run and fails with an error
 *   fatal         a PHP fatal error
 *
 * WordPress's own queries are seen through the "query" filter. The plugin
 * runs its queries on the mysqli link directly, so the link of $wpdb is
 * replaced by a subclass that checks every query.
 *
 * @package HoleInOneMigration
 */

// phpcs:disable -- Test tool, not part of the plugin.

if ( PHP_SAPI === 'cli' || ! is_file( '/tmp/holemi-fault' ) || ( $_POST['action'] ?? '' ) !== 'holemi_step' ) {
	return;
}

/**
 * Apply the fault if $sql matches. Returns the SQL to run (or false: run nothing, fail).
 *
 * @param string   $sql  Query.
 * @param callable $exec Runs a query on the real connection.
 */
function holemi_e2e_fault( $sql, $exec ) {
	$spec = @file_get_contents( '/tmp/holemi-fault' );
	if ( ! $spec || ! strpos( $spec, '|' ) ) {
		return $sql;
	}
	list( $re, $action ) = explode( '|', trim( $spec ), 2 );
	if ( ! preg_match( $re, $sql ) ) {
		return $sql;
	}
	if ( ! @unlink( '/tmp/holemi-fault' ) ) {
		return $sql; // Another request got it first.
	}
	@file_put_contents( '/tmp/holemi-fault.hit', $action . ' ' . substr( $sql, 0, 200 ) . "\n", FILE_APPEND );
	if ( 0 === strpos( $action, 'sleep:' ) ) {
		sleep( (int) substr( $action, 6 ) );
		return $sql;
	}
	if ( 'die-before' === $action ) {
		exit;
	}
	if ( 'die-after' === $action ) {
		$exec( $sql );
		exit;
	}
	if ( 'fail' === $action ) {
		return false;
	}
	if ( 'fatal' === $action ) {
		holemi_e2e_undefined_function(); // An uncaught Error: PHP fatal error.
	}
	return $sql;
}

class HOLEMI_E2E_Mysqli extends mysqli {
	#[\ReturnTypeWillChange]
	public function query( $sql, $mode = MYSQLI_STORE_RESULT ) {
		$self = $this;
		$sql  = holemi_e2e_fault(
			$sql,
			function ( $q ) use ( $self ) {
				return mysqli_query( $self, $q );
			}
		);
		if ( false === $sql ) {
			return parent::query( 'SELECT * FROM `holemi_e2e_injected_failure`', $mode );
		}
		return parent::query( $sql, $mode );
	}
}

// WordPress turns a pre-filled $wp_filter into hooks when it loads (since 4.7).
$GLOBALS['wp_filter']['query'][1][] = array(
	'function'      => function ( $sql ) {
		$r = holemi_e2e_fault(
			$sql,
			function ( $q ) {
				return mysqli_query( $GLOBALS['wpdb']->dbh, $q );
			}
		);
		return false === $r ? 'SELECT * FROM `holemi_e2e_injected_failure`' : $r;
	},
	'accepted_args' => 1,
);
// Before the plugin's AJAX handler runs: give $wpdb the checking link.
$GLOBALS['wp_filter']['admin_init'][-1000][] = array(
	'function'      => function () {
		global $wpdb;
		if ( ! ( $wpdb->dbh instanceof mysqli ) ) {
			return;
		}
		$host = DB_HOST;
		$port = null;
		if ( preg_match( '/^(.+):(\d+)$/', $host, $m ) ) {
			list( , $host, $port ) = $m;
		}
		$link = new HOLEMI_E2E_Mysqli( $host, DB_USER, DB_PASSWORD, DB_NAME, $port ? (int) $port : null );
		$wpdb->dbh = $link;
		$wpdb->set_charset( $link );
	},
	'accepted_args' => 0,
);
