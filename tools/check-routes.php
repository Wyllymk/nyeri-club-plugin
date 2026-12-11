<?php
/**
 * Route guard check. Every club REST route must name a permission callback.
 * Only these routes may be open to everyone:
 *   AuthController      4 sign in routes
 *   AppAuthController   1 device token route (checks the password inside)
 *   SmsController       1 provider callback (checks the shared token inside)
 *
 * Run: php tools/check-routes.php
 */
$dir   = dirname( __DIR__ ) . '/includes/Rest';
$files = glob( $dir . '/*Controller.php' );
$fail  = 0;
$open  = 0;
$total = 0;
$allow = array( 'AuthController.php' => 4, 'AppAuthController.php' => 1, 'SmsController.php' => 1 );
$seen  = array();

foreach ( $files as $file ) {
	$name = basename( $file );
	$src  = (string) file_get_contents( $file );
	$pos  = 0;
	while ( false !== ( $start = strpos( $src, '$this->route(', $pos ) ) ) {
		$next  = strpos( $src, '$this->route(', $start + 12 );
		$chunk = substr( $src, $start, ( false === $next ? strlen( $src ) : $next ) - $start );
		$pos   = $start + 12;
		++$total;
		if ( false === strpos( $chunk, 'permission_callback' ) ) {
			echo "FAIL $name: a route has no permission_callback\n";
			++$fail;
		}
		if ( preg_match( "/permission_callback'\\s*=>\\s*'__return_true'|permission_callback'\\s*=>\\s*array\\(\\s*__CLASS__, 'pub'/", $chunk ) ) {
			++$open;
			$seen[ $name ] = ( $seen[ $name ] ?? 0 ) + 1;
			if ( ! isset( $allow[ $name ] ) ) {
				echo "FAIL $name: an open route is not allowed in this file\n";
				++$fail;
			}
		}
	}
}

foreach ( $seen as $name => $count ) {
	if ( isset( $allow[ $name ] ) && $count > $allow[ $name ] ) {
		echo "FAIL $name: $count open routes, at most {$allow[ $name ]} allowed\n";
		++$fail;
	}
}
$max = array_sum( $allow );
if ( $open > $max ) {
	echo "FAIL $open open routes, at most $max allowed\n";
	++$fail;
}

echo $total . " routes checked, $open open (sign in and two guarded callbacks)\n";
echo $fail ? "$fail CHECK(S) FAILED\n" : "ALL PASSED\n";
exit( $fail ? 1 : 0 );
