<?php
/**
 * RG-102 R2-5 / R2-6 (standalone, own process):
 * - write abilities a user may not use are removed once the REST request is
 *   authenticated, and dropped from any listing that still has them;
 * - only an exact 'local' management_mode is local.
 *
 * Run: php tests/test-rwgc-agent-surface.php
 *
 * @package ReactWoo_Geo_Core
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['rwgc_t_options']   = array();
$GLOBALS['rwgc_t_caps']      = array();
$GLOBALS['rwgc_t_abilities'] = array();

function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['rwgc_t_options'] ) ? $GLOBALS['rwgc_t_options'][ $key ] : $default;
}
function update_option( $key, $value ) {
	$GLOBALS['rwgc_t_options'][ $key ] = $value;
	return true;
}
function current_user_can( $cap ) {
	return in_array( $cap, $GLOBALS['rwgc_t_caps'], true );
}
function __( $t ) {
	return $t;
}
function wp_has_ability( $name ) {
	return isset( $GLOBALS['rwgc_t_abilities'][ $name ] );
}
function wp_unregister_ability( $name ) {
	unset( $GLOBALS['rwgc_t_abilities'][ $name ] );
	return true;
}

/** Minimal REST response. */
final class RWGC_T_Response {
	/** @var mixed */
	public $data;
	/** @var int */
	public $status = 200;
	/** @param mixed $d Data. */
	public function __construct( $d ) { $this->data = $d; }
	/** @return mixed */
	public function get_data() { return $this->data; }
	/** @param mixed $d Data. */
	public function set_data( $d ) { $this->data = $d; }
	/** @param int $s Status. */
	public function set_status( $s ) { $this->status = (int) $s; }
}

require dirname( __DIR__ ) . '/includes/agent/class-rwgc-agent-writes-bootstrap.php';
RWGC_Agent_Writes_Bootstrap::load();
require dirname( __DIR__ ) . '/includes/platform/class-rwgc-wp-abilities-adapter.php';

$fails = 0;
$n     = 0;
function rwgc_t( $label, $ok ) {
	global $fails, $n;
	++$n;
	if ( ! $ok ) {
		++$fails;
		echo "FAIL {$label}\n";
	}
}

// --- R2-6 (before the connection class exists: no Cloud at all = local) ---
rwgc_t( 'no Cloud plugin code: local', 'local' === RWGC_Agent_Write_Policy::management_mode() );
require dirname( __DIR__ ) . '/includes/cloud/class-rwgc-cloud-connection.php';
$opt = RWGC_Cloud_Connection::OPTION;
rwgc_t( 'no connection record: local', 'local' === RWGC_Agent_Write_Policy::management_mode() );
update_option( $opt, array( 'state' => 'connected' ) );
rwgc_t( 'record without the key: default local', 'local' === RWGC_Agent_Write_Policy::management_mode() );
foreach ( array( 'null' => null, 'empty' => '', 'cloud' => 'cloud', 'Local' => 'Local', 'array' => array( 'local' ), 'true' => true ) as $label => $v ) {
	update_option( $opt, array( 'management_mode' => $v ) );
	rwgc_t( "management_mode {$label}: cloud", 'cloud' === RWGC_Agent_Write_Policy::management_mode() );
}
update_option( $opt, 'garbage' );
rwgc_t( 'corrupt record: cloud', 'cloud' === RWGC_Agent_Write_Policy::management_mode() );
update_option( $opt, array( 'management_mode' => 'local' ) );
rwgc_t( 'exact local: local', 'local' === RWGC_Agent_Write_Policy::management_mode() );

// --- R2-5 ---
RWGC_Agent_Write_Registry::set_provider_dir( 'reactwoo-geocore-pro', dirname( __DIR__ ) );
$spec = static function () {
	return array( 'title' => 'x' );
};
$auth = static function () {
	return true;
};
foreach ( array( 'geo.rule.save_draft' => 'targeting', 'geo.page.save_version' => 'page_versions' ) as $id => $group ) {
	$r = RWGC_Agent_Write_Registry::register(
		array(
			'id'               => $id,
			'group'            => $group,
			'label'            => $id,
			'description'      => $id,
			'provider'         => 'reactwoo-geocore-pro',
			'post_types'       => array( 'rwgc_visibility_rule' ),
			'meta_keys'        => array(),
			'input_schema'     => array( 'type' => 'object' ),
			'prepare'          => $spec,
			'authorize_object' => $auth,
		)
	);
	rwgc_t( "registered {$id}", true === $r );
}
$rule = RWGC_WP_Abilities_Adapter::ability_name( 'geo.rule.save_draft' );
$page = RWGC_WP_Abilities_Adapter::ability_name( 'geo.page.save_version' );

$reset = static function () use ( $rule, $page ) {
	$GLOBALS['rwgc_t_abilities'] = array( $rule => true, $page => true, 'reactwoo/list-capabilities' => true );
};

// Subscriber / application-password user with no agent capability.
$GLOBALS['rwgc_t_caps'] = array( 'read' );
$reset();
rwgc_t( 'pre-dispatch passes the result through', 'x' === RWGC_WP_Abilities_Adapter::prune_write_abilities( 'x' ) );
rwgc_t( 'subscriber: both write abilities removed', array( 'reactwoo/list-capabilities' ) === array_keys( $GLOBALS['rwgc_t_abilities'] ) );

$list = new RWGC_T_Response( array( array( 'name' => $rule ), array( 'name' => 'reactwoo/list-capabilities' ), array( 'name' => $page ) ) );
RWGC_WP_Abilities_Adapter::filter_write_abilities_response( $list );
rwgc_t( 'subscriber: listing filtered', array( array( 'name' => 'reactwoo/list-capabilities' ) ) === $list->data );

$one = new RWGC_T_Response( array( 'name' => $rule, 'label' => 'x' ) );
RWGC_WP_Abilities_Adapter::filter_write_abilities_response( $one );
rwgc_t( 'subscriber: single GET is 404', 404 === $one->status && 'rest_ability_not_found' === $one->data['code'] );

$read = new RWGC_T_Response( array( 'name' => 'reactwoo/list-capabilities' ) );
RWGC_WP_Abilities_Adapter::filter_write_abilities_response( $read );
rwgc_t( 'read abilities untouched', 200 === $read->status && 'reactwoo/list-capabilities' === $read->data['name'] );

// Agent with only the targeting capability.
$GLOBALS['rwgc_t_caps'] = array( RWGC_Agent_Write_Registry::wp_capability( 'targeting' ) );
$reset();
RWGC_WP_Abilities_Adapter::prune_write_abilities( null );
rwgc_t( 'targeting agent keeps only its group', isset( $GLOBALS['rwgc_t_abilities'][ $rule ] ) && ! isset( $GLOBALS['rwgc_t_abilities'][ $page ] ) );
$list = new RWGC_T_Response( array( array( 'name' => $rule ), array( 'name' => $page ) ) );
RWGC_WP_Abilities_Adapter::filter_write_abilities_response( $list );
rwgc_t( 'targeting agent listing', array( array( 'name' => $rule ) ) === $list->data );

// Anything that is not a response is passed through.
rwgc_t( 'non-response passed through', 'raw' === RWGC_WP_Abilities_Adapter::filter_write_abilities_response( 'raw' ) );

echo ( 0 === $fails ? 'OK' : 'FAILED' ) . " ({$n} checks, {$fails} failed)\n";
exit( 0 === $fails ? 0 : 1 );
