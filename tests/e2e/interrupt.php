<?php
/**
 * Cancelled, interrupted and resumed imports, over HTTP as the admin page
 * does it (see browser.php), with faults injected at exact moments by
 * fault.php. Runs inside a site's web container:
 *
 *   php interrupt.php <port> <archive in the import folder> [scenario ...]
 *
 * The site must differ from the archive in two ways the checks look at: its
 * blogname is LIVE (ARCHIVE in the archive) and wp-content/plugins/zz-marker/
 * zz-marker.php says "live" ("archive" in the archive). Every scenario starts
 * from that state and puts it back afterwards.
 *
 * After every scenario the site must be either completely the old one (blogname
 * LIVE, marker "live", no temporary tables, no job left) or completely the
 * imported one (ARCHIVE, "archive"), never a mix, and the page must have been
 * told the truth about which one it is.
 *
 * Prints PASS/FAIL lines. Exit code: 0 when every check passed.
 *
 * @package HoleInOneMigration
 */

// phpcs:disable -- Test tool, not part of the plugin.

$port    = (int) ( $argv[1] ?? 0 );
$archive = $argv[2] ?? '';
$only    = array_slice( $argv, 3 );
$base    = "http://localhost:$port";
$jar     = tempnam( sys_get_temp_dir(), 'jar' );
$fail    = 0;
$root    = '/var/www/html';
$marker  = "$root/wp-content/plugins/zz-marker/zz-marker.php";
$px      = getenv( 'WORDPRESS_TABLE_PREFIX' ) ?: 'wp_';

function pass( $m ) { echo "PASS  $m\n"; }
function fail( $m ) { global $fail; $fail = 1; echo "FAIL  $m\n"; }
function check( $ok, $m ) { $ok ? pass( $m ) : fail( $m ); return $ok; }

function curl_for( $url, array $opt = array() ) {
	global $base, $jar, $port;
	$url = 0 === strpos( $url, 'http' ) ? $url : $base . $url;
	$ch  = curl_init( $url );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECT_TO     => array( "localhost:$port:localhost:80" ),
			CURLOPT_TIMEOUT        => 180,
		)
	);
	if ( empty( $opt['anonymous'] ) ) {
		curl_setopt( $ch, CURLOPT_COOKIEFILE, $jar );
		curl_setopt( $ch, CURLOPT_COOKIEJAR, $jar );
	}
	if ( isset( $opt['post'] ) ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $opt['post'] );
	}
	if ( isset( $opt['headers'] ) ) {
		curl_setopt( $ch, CURLOPT_HTTPHEADER, $opt['headers'] );
	}
	return $ch;
}

function http( $url, array $opt = array() ) {
	$ch   = curl_for( $url, $opt );
	$body = curl_exec( $ch );
	$code = curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	$loc  = curl_getinfo( $ch, CURLINFO_REDIRECT_URL );
	curl_close( $ch );
	return array( $code, (string) $body, (string) $loc );
}

function decode( $code, $body ) {
	$j = json_decode( $body, true );
	return is_array( $j ) ? $j + array( 'http' => $code ) : array( 'raw' => trim( $body ), 'http' => $code );
}

function ajax( $action, array $fields, $anonymous = false ) {
	global $nonce;
	list( $code, $body ) = http( '/wp-admin/admin-ajax.php', array( 'post' => array( 'action' => $action, 'nonce' => $nonce ) + $fields, 'anonymous' => $anonymous ) );
	return decode( $code, $body );
}

/** Several AJAX calls at once; each starts $delay seconds after the one before. */
function ajax_parallel( array $calls, $delay = 1.0 ) {
	global $nonce;
	$mh  = curl_multi_init();
	$chs = array();
	foreach ( $calls as $i => $c ) {
		if ( $i > 0 ) {
			$until = microtime( true ) + $delay;
			do {
				curl_multi_exec( $mh, $running );
				curl_multi_select( $mh, 0.05 );
			} while ( microtime( true ) < $until );
		}
		$chs[ $i ] = curl_for( '/wp-admin/admin-ajax.php', array( 'post' => array( 'action' => $c[0], 'nonce' => $nonce ) + $c[1] ) );
		curl_multi_add_handle( $mh, $chs[ $i ] );
	}
	do {
		curl_multi_exec( $mh, $running );
		curl_multi_select( $mh, 0.1 );
	} while ( $running );
	$out = array();
	foreach ( $chs as $i => $ch ) {
		$out[ $i ] = decode( curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ), (string) curl_multi_getcontent( $ch ) );
		curl_multi_remove_handle( $mh, $ch );
	}
	return $out;
}

function is_auth( array $r ) {
	return ( isset( $r['raw'] ) && in_array( $r['raw'], array( '0', '-1' ), true ) ) || 'auth' === ( $r['data']['code'] ?? '' );
}

function describe( array $r ) {
	return isset( $r['raw'] ) ? 'HTTP ' . $r['http'] . ' "' . substr( $r['raw'], 0, 100 ) . '"' : substr( json_encode( $r['data'] ?? $r ), 0, 300 );
}

function login() {
	global $jar;
	@unlink( $jar );
	$jar = tempnam( sys_get_temp_dir(), 'jar' );
	http( '/wp-login.php' );
	list( $code, , $loc ) = http(
		'/wp-login.php',
		array(
			'post'    => array( 'log' => 'admin', 'pwd' => 'admin', 'testcookie' => '1', 'redirect_to' => '/wp-admin/' ),
			'headers' => array( 'Cookie: wordpress_test_cookie=WP%20Cookie%20check' ),
		)
	);
	return 302 === $code && false !== strpos( $loc, 'wp-admin' );
}

/** Load the admin page like a reload: returns the HOLEMI object (nonce, unfinished jobs). */
function reload() {
	global $nonce;
	list( $code, $body ) = http( '/wp-admin/admin.php?page=hole-in-one-migration&tab=import' );
	if ( 200 !== $code || ! preg_match( '/var HOLEMI = (\{.*?\});\s*\n/s', $body, $m ) ) {
		return null;
	}
	$cfg   = json_decode( $m[1], true );
	$nonce = $cfg['nonce'];
	return $cfg;
}

function db() {
	static $db = null;
	if ( ! $db ) {
		$db = mysqli_connect( getenv( 'WORDPRESS_DB_HOST' ), getenv( 'WORDPRESS_DB_USER' ), getenv( 'WORDPRESS_DB_PASSWORD' ), getenv( 'WORDPRESS_DB_NAME' ) );
	}
	return $db;
}
function q( $sql ) {
	$r = mysqli_query( db(), $sql );
	return $r instanceof mysqli_result ? $r->fetch_all() : $r;
}

function fault( $spec ) {
	@unlink( '/tmp/holemi-fault.hit' );
	if ( $spec ) {
		file_put_contents( '/tmp/holemi-fault', $spec );
	} else {
		@unlink( '/tmp/holemi-fault' );
	}
}
function fault_hit() {
	return is_file( '/tmp/holemi-fault.hit' ) ? trim( file_get_contents( '/tmp/holemi-fault.hit' ) ) : '';
}

/** Which site is live: "old", "new" or a description of the mix. */
function site_state() {
	global $marker;
	clearstatcache();
	$name = q( "SELECT option_value FROM {$GLOBALS['px']}options WHERE option_name = 'blogname'" )[0][0] ?? '?';
	$file = is_file( $marker ) ? ( false !== strpos( file_get_contents( $marker ), 'archive' ) ? 'archive' : 'live' ) : 'missing';
	$big  = is_file( '/var/www/html/wp-content/uploads/big/random.bin' ) ? 'yes' : 'no';
	$tmp  = count( q( "SHOW TABLES LIKE 'hi%'" ) ) + count( q( "SHOW TABLES LIKE 'hb%'" ) );
	$jobs = count( glob( '/var/www/html/wp-content/hole-in-one-migration-*/work/imp_*/state.json' ) );
	if ( 'LIVE' === $name && 'live' === $file && 'no' === $big && 0 === $tmp && 0 === $jobs ) {
		return 'old';
	}
	if ( 'ARCHIVE' === $name && 'archive' === $file && 'yes' === $big && 0 === $tmp ) {
		return 'new';
	}
	return "MIXED (blogname $name, marker $file, imported upload $big, $tmp temporary tables, $jobs unfinished jobs)";
}

/** Back to the old site: blogname LIVE, marker "live", no jobs. */
function reset_site() {
	global $marker, $root;
	fault( '' );
	q( "UPDATE {$GLOBALS['px']}options SET option_value = 'LIVE' WHERE option_name = 'blogname'" );
	file_put_contents( $marker, "<?php // live\n" );
	exec( 'rm -rf /var/www/html/wp-content/uploads/big' );
	foreach ( q( "SHOW TABLES" ) as $t ) {
		if ( preg_match( '/^h[ib]/', $t[0] ) ) {
			q( "DROP TABLE `{$t[0]}`" );
		}
	}
	foreach ( glob( "$root/wp-content/hole-in-one-migration-*/work/imp_*", GLOB_ONLYDIR ) as $d ) {
		exec( 'rm -rf ' . escapeshellarg( $d ) );
	}
	login();
	reload();
}

/** Fresh copy of the archive (an import may delete its archive when it is done). */
function start_import() {
	global $archive;
	$dir  = glob( '/var/www/html/wp-content/hole-in-one-migration-*/import' )[0];
	$name = 'run-' . bin2hex( random_bytes( 3 ) ) . '.tar.gz';
	copy( "$dir/$archive", "$dir/$name" );
	$r = ajax( 'holemi_import_start', array( 'source' => 'server', 'file' => $name ) );
	return $r['data']['id'] ?? null;
}

/**
 * The step loop of admin.js (runJob), without the waits: retries failed
 * requests, and after a login error polls holemi_status. Stops at $stop_phase
 * (before sending the step for it) or when the page would stop. Returns
 * array( outcome, last answer ). Outcomes: done, error, expired, gone, stopped.
 */
function run_like_page( $job, $stop_phase = null, $resume = false ) {
	$retry = false;
	for ( $n = 0; $n < 500; $n++ ) {
		$r = ajax( 'holemi_step', array( 'job' => $job, 'retry' => $retry ? 1 : 0, 'resume' => $resume ? 1 : 0 ) );
		$resume = false;
		if ( is_auth( $r ) ) {
			for ( $i = 0; $i < 40; $i++ ) {
				$s = ajax( 'holemi_status', array( 'job' => $job ), true );
				if ( 'done' === ( $s['data']['phase'] ?? '' ) ) {
					return array( 'done', $s );
				}
				if ( 'error' === ( $s['data']['status'] ?? '' ) ) {
					return array( 'expired', $s );
				}
				sleep( 1 );
			}
			return array( 'expired', $s );
		}
		if ( 'gone' === ( $r['data']['code'] ?? '' ) ) {
			return array( 'gone', $r );
		}
		if ( empty( $r['success'] ) ) {
			$retry = true;
			continue;
		}
		$d = $r['data'];
		if ( 'busy' === ( $d['status'] ?? '' ) ) {
			sleep( 1 );
			continue;
		}
		$retry = false;
		if ( 'error' === $d['status'] ) {
			return array( 'error', $r );
		}
		if ( 'done' === $d['phase'] ) {
			return array( 'done', $r );
		}
		if ( $stop_phase && $d['phase'] === $stop_phase ) {
			return array( 'stopped', $r );
		}
	}
	return array( 'stuck', $r );
}

/** The Resume button on a reloaded page: the job must be listed, then run it. */
function resume_after_reload( $job, $label ) {
	if ( ! login() ) {
		fail( "$label: cannot log in after the interruption" );
		return array( 'nologin', array() );
	}
	$cfg  = reload();
	$ids  = array_column( (array) ( $cfg['jobs'] ?? array() ), 'id' );
	if ( ! check( in_array( $job, $ids, true ), "$label: the reloaded page offers to resume the import" ) ) {
		return array( 'notlisted', array() );
	}
	return run_like_page( $job, null, true );
}

/**
 * What the page makes of a cancel answer (cancelJob in admin.js): asks again
 * while the server is still busy with a step, and after a logout (the step
 * switched the database) asks holemi_status. Returns cancelled, finished or failed.
 */
function cancel_outcome( $job, array $first = null ) {
	for ( $try = 0; $try < 5; $try++ ) {
		$r = $first ? $first : ajax( 'holemi_cancel', array( 'job' => $job ) );
		$first = null;
		if ( ! empty( $r['data']['cancelled'] ) || 'gone' === ( $r['data']['code'] ?? '' ) ) {
			return 'cancelled';
		}
		if ( ! empty( $r['success'] ) ) {
			return 'done' === ( $r['data']['phase'] ?? '' ) ? 'finished' : 'failed';
		}
		if ( is_auth( $r ) ) {
			for ( $i = 0; $i < 40; $i++ ) {
				$st = ajax( 'holemi_status', array( 'job' => $job ), true );
				if ( 'done' === ( $st['data']['phase'] ?? '' ) ) {
					return 'finished';
				}
				if ( 'swap' !== ( $st['data']['phase'] ?? '' ) || 'error' === ( $st['data']['status'] ?? '' ) ) {
					return 'failed';
				}
				sleep( 1 );
			}
			return 'failed';
		}
		echo '   cancel answered ', describe( $r ), ", asking again\n";
		sleep( 1 );
	}
	return 'failed';
}

/** A cancel that the page reports as $outcome left the site in the matching state. */
function cancel_matches( $label, $outcome ) {
	$now = site_state();
	if ( 'cancelled' === $outcome ) {
		check( 'old' === $now, "$label: page says cancelled, and the site is unchanged (is $now)" );
	} elseif ( 'finished' === $outcome ) {
		check( 'new' === $now, "$label: page says the import was already complete, and it is (is $now)" );
	} else {
		fail( "$label: the page could not tell what happened (site is $now)" );
	}
}

function want( $label, $state ) {
	$now = site_state();
	check( $now === $state, "$label: site is " . ( 'old' === $state ? 'unchanged' : 'fully imported' ) . " (is $now)" );
}

$scenarios = array();

// Baseline: a plain import works with this archive.
$scenarios['plain'] = function () {
	$job = start_import();
	list( $out, $r ) = run_like_page( $job );
	check( 'done' === $out, 'plain import finishes (' . $out . ': ' . describe( $r ) . ')' );
	want( 'plain', 'new' );
};

// Cancel with no request running, right before the swap.
$scenarios['cancel-before-swap'] = function () {
	$job = start_import();
	list( $out ) = run_like_page( $job, 'swap' );
	check( 'stopped' === $out, "cancel-before-swap: import reached the swap phase ($out)" );
	$out = cancel_outcome( $job );
	check( 'cancelled' === $out, "cancel-before-swap: page says cancelled ($out)" );
	cancel_matches( 'cancel-before-swap', $out );
};

// Cancel clicked while the swap request is running (it takes 5 s): the
// server finishes the swap first, so the page must say the import is complete.
// With a 25 s swap the cancel gives up waiting (20 s) once and asks again.
foreach ( array( 5, 25 ) as $secs ) {
	$scenarios[ "cancel-during-swap-{$secs}s" ] = function () use ( $secs ) {
		$job = start_import();
		run_like_page( $job, 'swap' );
		fault( "/^RENAME TABLE/|sleep:$secs" );
		list( $step, $cancel ) = ajax_parallel( array( array( 'holemi_step', array( 'job' => $job ) ), array( 'holemi_cancel', array( 'job' => $job ) ) ) );
		echo '   step: ', describe( $step ), "\n   cancel: ", describe( $cancel ), "\n";
		$out = cancel_outcome( $job, $cancel );
		check( 'finished' === $out, "cancel-during-swap-{$secs}s: page says the import was already complete ($out)" );
		cancel_matches( "cancel-during-swap-{$secs}s", $out );
	};
}

// The request doing the swap dies right after RENAME TABLE, before its checkpoint.
$scenarios['die-after-swap'] = function () {
	$job = start_import();
	run_like_page( $job, 'swap' );
	fault( '/^RENAME TABLE/|die-after' );
	list( $out, $r ) = run_like_page( $job );
	check( '' !== fault_hit(), 'die-after-swap: fault was triggered' );
	check( 'done' === $out, "die-after-swap: the page finishes the import after the lost answer ($out: " . describe( $r ) . ')' );
	want( 'die-after-swap', 'new' );
};

// The request dies right before RENAME TABLE.
$scenarios['die-before-swap'] = function () {
	$job = start_import();
	run_like_page( $job, 'swap' );
	fault( '/^RENAME TABLE/|die-before' );
	list( $out, $r ) = run_like_page( $job );
	check( 'done' === $out, "die-before-swap: retried and finished ($out: " . describe( $r ) . ')' );
	want( 'die-before-swap', 'new' );
};

// RENAME TABLE fails: error shown, nothing changed; reload, Resume finishes it.
$scenarios['swap-fails-then-resume'] = function () {
	$job = start_import();
	run_like_page( $job, 'swap' );
	fault( '/^RENAME TABLE/|fail' );
	list( $out, $r ) = run_like_page( $job );
	check( 'error' === $out, "swap-fails-then-resume: the page shows the error ($out: " . describe( $r ) . ')' );
	$now = site_state();
	check( 0 === strpos( $now, 'MIXED' ), "swap-fails-then-resume: files in place, database not yet switched, job kept for Resume ($now)" );
	list( $out, $r ) = resume_after_reload( $job, 'swap-fails-then-resume' );
	check( 'done' === $out, "swap-fails-then-resume: Resume finishes the import ($out: " . describe( $r ) . ')' );
	want( 'swap-fails-then-resume', 'new' );
};

// The browser goes away (tab closed, network gone) between two steps, in
// every phase; on the reloaded page, Resume must finish the import. (Extract
// runs no SQL to slow down; killed workers mid-extract are covered elsewhere.)
// A query that sleeps longer than the step budget (3 s, set on the test site)
// makes the step end in that phase; validate and swap need no help.
$stop_in = array(
	'validate'      => null,
	'db_import'     => '/^DROP TABLE IF EXISTS `hi/',
	'replace'       => '/^SELECT MIN\\(/',
	'install_files' => '/^INSERT INTO `hi[a-z0-9]*_options`.*holemi_post_import/',
	'swap'          => null,
);
foreach ( $stop_in as $ph => $re ) {
	$scenarios[ "resume-at-$ph" ] = function () use ( $ph, $re ) {
		$job = start_import();
		if ( $re ) {
			fault( "$re|sleep:4" );
		}
		if ( 'validate' !== $ph ) {
			list( $out, $r ) = run_like_page( $job, $ph );
			if ( 'stopped' !== $out ) {
				echo "SKIP  resume-at-$ph: no step ended in phase $ph ($out)\n";
				return;
			}
		}
		list( $out, $r ) = resume_after_reload( $job, "resume-at-$ph" );
		check( 'done' === $out, "resume-at-$ph: Resume finishes the import ($out: " . describe( $r ) . ')' );
		want( "resume-at-$ph", 'new' );
	};
}

// The PHP worker is killed in the middle of a phase, and the browser is
// gone too: reload, Resume.
$mid = array(
	'db_import' => '/^DROP TABLE IF EXISTS `hi/',
	'replace'   => '/^SELECT MIN\(/',
);
foreach ( $mid as $ph => $re ) {
	$scenarios[ "killed-in-$ph" ] = function () use ( $ph, $re ) {
		$job = start_import();
		fault( "$re|die-before" );
		for ( $i = 0; $i < 200 && '' === fault_hit(); $i++ ) {
			$r = ajax( 'holemi_step', array( 'job' => $job ) );
			if ( 'done' === ( $r['data']['phase'] ?? '' ) ) {
				break;
			}
		}
		if ( ! check( '' !== fault_hit(), "killed-in-$ph: worker killed in phase $ph (" . fault_hit() . ')' ) ) {
			return;
		}
		list( $out, $r ) = resume_after_reload( $job, "killed-in-$ph" );
		check( 'done' === $out, "killed-in-$ph: Resume finishes the import ($out: " . describe( $r ) . ')' );
		want( "killed-in-$ph", 'new' );
	};
}

// Cancel while a step is working on the database import or the search &
// replace (the step holds the job lock for 5 s): the cancel waits for it,
// then undoes everything.
foreach ( $mid as $ph => $re ) {
	$scenarios[ "cancel-during-$ph" ] = function () use ( $ph, $re ) {
		$job = start_import();
		fault( "$re|sleep:5" );
		$step = null;
		for ( $i = 0; $i < 200; $i++ ) {
			list( $step, $cancel ) = ajax_parallel( array( array( 'holemi_step', array( 'job' => $job ) ), array( 'holemi_cancel', array( 'job' => $job ) ) ), 1.0 );
			if ( '' !== fault_hit() || ! empty( $cancel['data']['cancelled'] ) ) {
				break;
			}
		}
		echo '   fault: ', fault_hit(), "\n   step: ", describe( $step ), "\n   cancel: ", describe( $cancel ), "\n";
		$out = cancel_outcome( $job, $cancel );
		check( 'cancelled' === $out, "cancel-during-$ph: page says cancelled ($out)" );
		cancel_matches( "cancel-during-$ph", $out );
	};
}

// Cancel clicked while a step is moving the files into place: the cancel
// loads the job while the step still works, and must then undo what the step
// did (it may not use what it read before the step finished). The step gets
// 20 s, so the slowed-down fixups (4 s) and the file moves fit in one request.
$scenarios['cancel-during-install'] = function () {
	$job = start_import();
	fault( '/^SELECT MIN\\(/|sleep:4' );
	list( $out ) = run_like_page( $job, 'replace' );
	if ( ! check( 'stopped' === $out, "cancel-during-install: import reached phase replace ($out)" ) ) {
		return;
	}
	$file  = glob( "/var/www/html/wp-content/hole-in-one-migration-*/work/$job/state.json" )[0];
	$state = json_decode( file_get_contents( $file ), true );
	$state['budget'] = $state['budget_max'] = 20;
	file_put_contents( $file, json_encode( $state ) );
	fault( '/^INSERT INTO `hi[a-z0-9]*_options`.*holemi_post_import/|sleep:4' );
	list( $step, $cancel ) = ajax_parallel( array( array( 'holemi_step', array( 'job' => $job ) ), array( 'holemi_cancel', array( 'job' => $job ) ) ), 1.0 );
	echo '   step: ', describe( $step ), "\n   cancel: ", describe( $cancel ), "\n";
	check( 'swap' === ( $step['data']['phase'] ?? '' ), 'cancel-during-install: the step moved all files into place before the cancel ran (' . ( $step['data']['phase'] ?? '?' ) . ')' );
	$out = cancel_outcome( $job, $cancel );
	check( 'cancelled' === $out, "cancel-during-install: page says cancelled ($out)" );
	cancel_matches( 'cancel-during-install', $out );
};

// Cancel clicked while the step that was sent just before it is still
// waiting for PHP (WordPress still loading): the cancel gets the job first.
$scenarios['cancel-before-step-starts'] = function () {
	$job = start_import();
	run_like_page( $job, 'swap' );
	fault( '/./|sleep:3' );
	list( $step, $cancel ) = ajax_parallel( array( array( 'holemi_step', array( 'job' => $job ) ), array( 'holemi_cancel', array( 'job' => $job ) ) ), 0.5 );
	echo '   step: ', describe( $step ), "\n   cancel: ", describe( $cancel ), "\n";
	$out = cancel_outcome( $job, $cancel );
	check( 'cancelled' === $out, "cancel-before-step-starts: page says cancelled ($out)" );
	cancel_matches( 'cancel-before-step-starts', $out );
};

// The login is lost in the middle of the import, long before the database
// switch (here: the request carries a wrong nonce). holemi_status must show a
// phase other than swap, so the page reports it at once instead of waiting
// for a switch that cannot have happened; after logging in again and
// reloading, Resume finishes the import.
$scenarios['login-lost-before-swap'] = function () {
	global $nonce;
	$job = start_import();
	fault( '/^SELECT MIN\\(/|sleep:4' );
	list( $out ) = run_like_page( $job, 'replace' );
	check( 'stopped' === $out, "login-lost-before-swap: import reached phase replace ($out)" );
	$good  = $nonce;
	$nonce = 'expired-nonce';
	$r     = ajax( 'holemi_step', array( 'job' => $job ) );
	$nonce = $good;
	check( is_auth( $r ), 'login-lost-before-swap: the step is refused as a login error (' . describe( $r ) . ')' );
	$st = ajax( 'holemi_status', array( 'job' => $job ), true );
	check( 'replace' === ( $st['data']['phase'] ?? '' ), 'login-lost-before-swap: holemi_status says phase replace, so the page stops waiting at once (' . describe( $st ) . ')' );
	list( $out, $r ) = resume_after_reload( $job, 'login-lost-before-swap' );
	check( 'done' === $out, "login-lost-before-swap: Resume finishes the import ($out: " . describe( $r ) . ')' );
	want( 'login-lost-before-swap', 'new' );
};

// The very first step dies (PHP fatal error while WordPress loads).
$scenarios['fatal-first-step'] = function () {
	$job = start_import();
	fault( '/./|fatal' );
	$r = ajax( 'holemi_step', array( 'job' => $job, 'retry' => 0, 'resume' => 0 ) );
	echo '   first step answered: ', describe( $r ), "\n";
	check( ! is_auth( $r ), 'fatal-first-step: a crash is not reported as an expired login (' . describe( $r ) . ')' );
	list( $out, $r ) = run_like_page( $job );
	check( 'done' === $out, "fatal-first-step: retried and finished ($out: " . describe( $r ) . ')' );
	want( 'fatal-first-step', 'new' );
};

if ( ! check( login(), "site $port: admin can log in" ) || ! ( $cfg = reload() ) ) {
	exit( 1 );
}
// A full URL would point at the site address, which can be another host than
// the one the page was opened on (www, a hosts entry): no login cookie there.
check( 0 === strpos( $cfg['ajax'], '/' ) && 0 !== strpos( $cfg['ajax'], '//' ), 'the page sends its requests to its own host (ajax: ' . $cfg['ajax'] . ')' );
foreach ( $scenarios as $name => $fn ) {
	if ( $only && ! in_array( $name, $only, true ) ) {
		continue;
	}
	echo "== $name\n";
	reset_site();
	$fn();
}
reset_site();
@unlink( $jar );
exit( $fail );
