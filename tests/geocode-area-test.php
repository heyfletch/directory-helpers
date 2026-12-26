<?php
/**
 * Plain-PHP test for DH_Geocode_Area_Terms_Command::pick_place().
 *
 * Run: php tests/geocode-area-test.php
 * Exits 0 on pass, 1 on any failure.
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('WP_CLI', true);
class WP_CLI {
    public static function add_command() {}
}
class WP_CLI_Command {}
require_once dirname(__DIR__) . '/includes/cli/class-geocode-area-terms-command.php';

$row = function ($type, $state, $lat) {
    return array('addresstype' => $type, 'lat' => $lat, 'lon' => 1, 'address' => array('ISO3166-2-lvl4' => 'US-' . $state));
};
$cases = array(
    'the county comes first, the city wins' => array(array($row('county', 'OH', 39.4), $row('city', 'OH', 41.2)), 'OH', 41.2),
    'a town in another state is passed over' => array(array($row('town', 'PA', 40.0), $row('village', 'OH', 41.5)), 'oh', 41.5),
    'only a county gives nothing'            => array(array($row('county', 'OH', 39.4)), 'OH', null),
    'no results gives nothing'               => array(array(), 'OH', null),
);
$failures = 0;
foreach ($cases as $label => $c) {
    $got = DH_Geocode_Area_Terms_Command::pick_place($c[0], $c[1]);
    $ok  = ($got ? $got['lat'] : null) === $c[2];
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
}
exit($failures ? 1 : 0);
