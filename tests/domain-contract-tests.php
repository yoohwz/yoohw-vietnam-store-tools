<?php
/** Standalone VST-50 payment and shipment domain contracts. */
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/support/assertions.php';

$test_options = [];
function get_option( $key, $default = false ) { global $test_options; return $test_options[ $key ] ?? $default; }
require dirname( __DIR__ ) . '/includes/class-vietnam-commerce-kit-admin-menu.php';
$payment_option = Yoohw_Vietnam_Store_Tools_Admin_Menu::OPTION_PAYMENT_RECONCILIATION;
$test_options[ $payment_option ] = 'yes';
$test_filters = [];
$test_actor_allowed = true;
$test_uuid = 0;
$test_orders = [];
$test_persisted = [];
$test_order_storage_mode = 'legacy';
$test_trashed_orders = [];
$test_factory_clones = false;
function __( $value ) { return $value; }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( (string) $value ); }
function sanitize_textarea_field( $value ) { return trim( (string) $value ); }
function absint( $value ) { return abs( (int) $value ); }
function wp_parse_args( $value, $defaults ) { return array_merge( $defaults, (array) $value ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function esc_url_raw( $value ) { return (string) $value; }
function wp_generate_uuid4() { global $test_uuid; return sprintf( '00000000-0000-4000-8000-%012d', ++$test_uuid ); }
function apply_filters( $hook, $value ) { global $test_filters; return isset( $test_filters[ $hook ] ) ? $test_filters[ $hook ] : $value; }
function do_action() {}
function current_user_can() { global $test_actor_allowed; return $test_actor_allowed; }
function get_current_user_id() { return 7; }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wc_format_decimal( $value, $decimals = 0 ) { return number_format( (float) $value, $decimals, '.', '' ); }
function wc_get_price_decimals() { return 0; }
function wc_get_order_statuses() { return [ 'wc-pending' => 'Pending', 'wc-completed' => 'Completed' ]; }
function get_post_stati() { return [ 'trash' => new stdClass(), 'auto-draft' => new stdClass() ]; }
function wc_get_order( $value ) {
	global $test_orders, $test_persisted, $test_factory_clones;
	$id = $value instanceof WC_Order ? $value->get_id() : $value;
	if ( $test_factory_clones ) {
		if ( ! isset( $test_persisted[ $id ] ) ) { return false; }
		$order = new WC_Order( $id );
		$order->read_meta_data( true );
		return $order;
	}
	return $value instanceof WC_Order ? $value : ( isset( $test_orders[ $id ] ) ? $test_orders[ $id ] : false );
}
function wc_get_orders( $args ) {
	global $test_orders, $test_order_storage_mode, $test_trashed_orders;
	// CPT ignores HPOS-only meta_query; both stores support the meta_* shortcut.
	if ( ! isset( $args['meta_key'], $args['meta_compare'] ) || 'EXISTS' !== $args['meta_compare'] ) {
		return 'legacy' === $test_order_storage_mode ? [] : false;
	}
	$key = $args['meta_key'];
	$found = [];
	foreach ( $test_orders as $id => $order ) {
		if ( isset( $test_trashed_orders[ $id ] ) && ( ! is_array( $args['status'] ) || ! in_array( 'trash', $args['status'], true ) ) ) {
			continue;
		}
		if ( array_key_exists( $key, $order->meta ) ) {
			$found[] = $id;
		}
	}
	return $found;
}
class WP_Error {
	private $code;
	public function __construct( $code ) { $this->code = $code; }
	public function get_error_code() { return $this->code; }
}
class WC_Order {
	public $meta = [];
	public $saves = 0;
	private $pending = [];
	private $id;
	public function __construct( $id = 50 ) { $this->id = $id; }
	public function get_id() { return $this->id; }
	public function get_total() { return '100000'; }
	public function get_currency() { return 'VND'; }
	public function get_meta( $key ) { return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; $this->pending[ $key ] = true; }
	public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); $this->pending[ $key ] = false; }
	public function read_meta_data( $force = false ) { global $test_persisted; if ( $force && isset( $test_persisted[ $this->id ] ) ) { $this->meta = $test_persisted[ $this->id ]; $this->pending = []; } }
	public function save() {
		global $test_orders, $test_persisted;
		++$this->saves;
		$persisted = isset( $test_persisted[ $this->id ] ) ? $test_persisted[ $this->id ] : [];
		foreach ( $this->pending as $key => $updated ) {
			if ( $updated ) { $persisted[ $key ] = $this->meta[ $key ]; }
			else { unset( $persisted[ $key ] ); }
		}
		$test_persisted[ $this->id ] = $persisted;
		$this->meta = $persisted;
		$this->pending = [];
		$test_orders[ $this->id ] = $this;
	}
}
require dirname( __DIR__ ) . '/includes/class-vietnam-commerce-kit-shipping.php';
require dirname( __DIR__ ) . '/includes/class-vietnam-commerce-kit-shipment-identity.php';
require dirname( __DIR__ ) . '/includes/class-vietnam-commerce-kit-shipment-tracking.php';
require dirname( __DIR__ ) . '/includes/class-vietnam-commerce-kit-payment-reconciliation.php';

$payment = new WC_Order();
$reader = 'Yoohw_Vietnam_Store_Tools_Payment_Reconciliation';
vst_assert_same( 'unreconciled', $reader::get_order_data( $payment )['state'], 'Old order has deterministic payment default' );
vst_assert_same( 0, $payment->saves, 'Read does not migrate old payment order' );
$observation = $reader::record_manual_observation( $payment, [ 'amount' => '100000', 'currency' => 'VND', 'reference' => 'QR instruction', 'trust' => 'external_verified' ] );
vst_assert_same( 'manual', $observation['trust'], 'Caller trust flag cannot promote manual evidence' );
vst_assert_same( '', $observation['transaction_id'], 'Manual reference is not provider transaction ID' );
$match = $reader::match_manual_observation( $payment, $observation['id'] );
vst_assert_same( 'reconciled', $reader::get_order_data( $payment )['state'], 'Exact manual match reconciles' );
vst_assert_same( 'manual', $reader::get_order_data( $payment )['trust'], 'Manual match stays manual on read' );
$reader::reverse_entry( $payment, $match['id'] );
vst_assert_same( 'recorded', $reader::get_order_data( $payment )['state'], 'Reversal recomputes active observation' );
$partial = $reader::record_manual_observation( $payment, [ 'amount' => '50000', 'currency' => 'VND' ] );
vst_assert_true( is_wp_error( $reader::match_manual_observation( $payment, $partial['id'] ) ), 'Partial observation cannot reconcile' );
vst_assert_true( is_wp_error( $reader::record_manual_observation( $payment, [ 'amount' => '100000.49', 'currency' => 'VND' ] ) ), 'Excess precision cannot be rounded into a manual match' );
vst_assert_true( is_wp_error( $reader::record_manual_observation( $payment, [ 'amount' => '100000', 'currency' => 'VND', 'observed_at' => '2026-02-31T00:00:00Z' ] ) ), 'Invalid calendar timestamp cannot be normalized into evidence' );
$wrong_currency = $reader::record_manual_observation( $payment, [ 'amount' => '100000', 'currency' => 'USD' ] );
vst_assert_true( is_wp_error( $reader::match_manual_observation( $payment, $wrong_currency['id'] ) ), 'Currency mismatch cannot reconcile' );
$correction = $reader::record_manual_observation( $payment, [ 'amount' => '100000', 'currency' => 'VND' ], [ 'supersedes' => $partial['id'] ] );
vst_assert_same( $partial['id'], $correction['supersedes'], 'Correction links to prior observation' );
vst_assert_true( is_wp_error( $reader::match_manual_observation( $payment, $partial['id'] ) ), 'Superseded observation cannot match' );
$test_actor_allowed = false;
vst_assert_true( is_wp_error( $reader::record_manual_observation( $payment, [ 'amount' => '100000', 'currency' => 'VND' ] ) ), 'Manual write requires order capability' );
$test_actor_allowed = true;
vst_assert_true( is_wp_error( $reader::record_verified_evidence( $payment, 'bank', [ 'verified' => true ] ) ), 'Unregistered source cannot verify' );
$test_filters['yoohw_vietnam_store_tools_payment_evidence_sources'] = [ 'bank' => static function ( $order, $evidence ) { return $evidence; } ];
$proof = [ 'amount' => '100000', 'currency' => 'VND', 'transaction_id' => 'TX-1', 'observed_at' => '2026-09-26T00:00:00Z' ];
$rounded_proof = $proof;
$rounded_proof['amount'] = '100000.49';
vst_assert_true( is_wp_error( $reader::record_verified_evidence( $payment, 'bank', $rounded_proof ) ), 'Excess precision cannot become externally verified' );
vst_assert_true( is_wp_error( $reader::record_verified_evidence( $payment, 'manual', $proof ) ), 'Reserved manual source cannot produce external trust' );
$verified = $reader::record_verified_evidence( $payment, 'bank', $proof );
vst_assert_same( 'external_verified', $reader::get_order_data( $payment )['trust'], 'Registered proof yields external trust' );
$other_payment = new WC_Order( 51 );
vst_assert_true( is_wp_error( $reader::record_verified_evidence( $other_payment, 'bank', $proof ) ), 'Legacy storage rejects cross-order transaction reuse' );
$test_trashed_orders[ $payment->get_id() ] = true;
$trashed_conflict = new WC_Order( 53 );
vst_assert_true( is_wp_error( $reader::record_verified_evidence( $trashed_conflict, 'bank', $proof ) ), 'Legacy storage retains transaction ownership in Trash' );
$test_order_storage_mode = 'hpos';
$third_payment = new WC_Order( 52 );
vst_assert_true( is_wp_error( $reader::record_verified_evidence( $third_payment, 'bank', $proof ) ), 'HPOS rejects cross-order transaction reuse' );
$hpos_trashed_conflict = new WC_Order( 54 );
vst_assert_true( is_wp_error( $reader::record_verified_evidence( $hpos_trashed_conflict, 'bank', $proof ) ), 'HPOS retains transaction ownership in Trash' );
$test_order_storage_mode = 'legacy';
vst_assert_same( $verified['id'], $reader::record_verified_evidence( $payment, 'bank', $proof )['id'], 'Identical transaction is idempotent' );
$conflict = $proof;
$conflict['observed_at'] = '2026-09-26T01:00:00Z';
vst_assert_true( is_wp_error( $reader::record_verified_evidence( $payment, 'bank', $conflict ) ), 'Conflicting transaction replay fails' );
$reader::reverse_entry( $payment, $verified['id'] );
vst_assert_same( 'manual', $reader::get_order_data( $payment )['trust'], 'External reversal cannot upgrade manual evidence' );
vst_assert_true( is_wp_error( $reader::record_verified_evidence( $payment, 'bank', $proof ) ), 'Reversed transaction cannot be silently reactivated' );

$test_filters['yoohw_vietnam_store_tools_shipping_providers'] = [ 'carrier' => [ 'id' => 'carrier', 'name' => 'Carrier' ] ];
$shipment = new WC_Order();
$shipping = 'Yoohw_Vietnam_Store_Tools_Shipping';
$identity = 'Yoohw_Vietnam_Store_Tools_Shipment_Identity';
$tracking = 'Yoohw_Vietnam_Store_Tools_Shipment_Tracking';
$shipping::update_order_shipping_data( $shipment, 'carrier', [ 'tracking_code' => 'OLD', 'status_id' => 'in_transit' ] );
$legacy = $identity::get_current_shipment( $shipment );
vst_assert_same( 'legacy:50', $legacy['id'], 'Existing shipping projection has virtual identity' );
vst_assert_same( '', $shipment->get_meta( $identity::META_CURRENT_ID ), 'Legacy read does not persist identity' );
$shipping::update_order_shipping_data( $shipment, 'carrier', [ 'tracking_code' => 'CORRECTED' ] );
vst_assert_same( 'legacy:50', $identity::get_current_shipment( $shipment )['id'], 'Legacy tracking correction does not replace shipment' );
vst_assert_same( '', $shipment->get_meta( '_yoohw_vietnam_store_tools_shipment_exception_history' ), 'Legacy projection write creates no exception history' );
$tracking::add_timeline_event( $shipment, [ 'status' => 'in_transit' ] );
$old_event = $tracking::get_timeline( $shipment )[0];
vst_assert_same( [ 'id', 'status', 'location', 'note', 'occurred_at', 'created_at', 'user_id' ], array_keys( $old_event ), 'Timeline event shape remains unchanged' );
$old_id = $identity::get_current_shipment( $shipment )['id'];
$replacement = $identity::replace_shipment( $shipment, 'carrier', [ 'provider' => 'bogus', 'provider_name' => 'Spoof', 'tracking_code' => 'NEW', 'status_id' => 'created' ], [ 'expected_shipment_id' => $old_id ] );
vst_assert_true( ! is_wp_error( $replacement ), 'Explicit replacement succeeds' );
vst_assert_true( $replacement['id'] !== $old_id, 'Replacement advances identity' );
vst_assert_same( 'carrier', $shipment->get_meta( $shipping::META_PROVIDER ), 'Replacement uses registered provider' );
vst_assert_same( $old_id, $replacement['parent_id'], 'Replacement returns predecessor identity' );
vst_assert_true( is_wp_error( $shipping::update_order_shipping_data_for_shipment( $shipment, 'carrier', [ 'status_id' => 'delivered' ], $old_id ) ), 'Stale identity-aware shipping update fails' );
vst_assert_true( is_wp_error( $tracking::add_timeline_event( $shipment, [ 'status' => 'delivered', 'expected_shipment_id' => $old_id ] ) ), 'Stale timeline update fails' );
$tracking::delete_timeline_event( $shipment, $old_event['id'] );
vst_assert_same( 'created', $shipment->get_meta( $shipping::META_STATUS_ID ), 'Deleting predecessor event cannot restore stale status' );
$identity::close_current( $shipment, $replacement['id'] );
vst_assert_same( '', $shipment->get_meta( '_yoohw_vietnam_store_tools_shipment_exception_history' ), 'Cancellation does not write exception history' );
vst_assert_true( is_wp_error( $tracking::add_timeline_event( $shipment, [ 'status' => 'delivered' ] ) ), 'Cancelled current shipment cannot receive status' );
vst_assert_same( 'cancelled', $shipment->get_meta( $shipping::META_STATUS_ID ), 'Cancellation remains current projection' );
$manual_shipping = ( new ReflectionClass( $shipping ) )->newInstanceWithoutConstructor();
$manual_update = new ReflectionMethod( $shipping, 'update_order_manual_shipping_data' );
vst_assert_true( is_wp_error( $manual_update->invoke( $manual_shipping, $shipment, [ 'tracking_code' => 'OLD-AGAIN', 'status_id' => 'manual' ] ) ), 'Manual shipping save rejects closed shipment' );
vst_assert_same( 'NEW', $shipment->get_meta( $shipping::META_TRACKING_CODE ), 'Rejected manual save preserves tracking code' );
vst_assert_same( 'cancelled', $shipment->get_meta( $shipping::META_STATUS_ID ), 'Rejected manual save preserves cancellation status' );
$tracking::delete_timeline_event( $shipment, 'missing-event' );
vst_assert_same( 'cancelled', $shipment->get_meta( $shipping::META_STATUS_ID ), 'Timeline deletion cannot reopen cancelled shipment' );

$legacy_timeline_order = new WC_Order();
$shipping::update_order_shipping_data( $legacy_timeline_order, 'carrier', [ 'tracking_code' => 'PRE-UPGRADE', 'status_id' => 'delivered' ] );
$legacy_timeline_order->update_meta_data( $tracking::META_TIMELINE, [ [ 'id' => 'old-event', 'status' => 'delivered', 'location' => '', 'note' => '', 'occurred_at' => '2026-09-01T00:00:00+00:00', 'created_at' => '2026-09-01T00:00:00+00:00', 'user_id' => 0 ] ] );
$legacy_timeline_order->save();
$legacy_id = $identity::get_current_shipment( $legacy_timeline_order )['id'];
$identity::replace_shipment( $legacy_timeline_order, 'carrier', [ 'tracking_code' => 'POST-UPGRADE', 'status_id' => 'created' ], [ 'expected_shipment_id' => $legacy_id ] );
$tracking::delete_timeline_event( $legacy_timeline_order, 'old-event' );
vst_assert_same( 'created', $legacy_timeline_order->get_meta( $shipping::META_STATUS_ID ), 'Unbound legacy event cannot restore predecessor after replacement' );

$stale_order = new WC_Order( 80 );
$shipping::update_order_shipping_data( $stale_order, 'carrier', [ 'tracking_code' => 'FIRST', 'status_id' => 'in_transit' ] );
$old_identity = $identity::get_current_shipment( $stale_order )['id'];
$fresh_order = new WC_Order( 80 );
$fresh_order->read_meta_data( true );
$new_identity = $identity::replace_shipment( $fresh_order, 'carrier', [ 'tracking_code' => 'SECOND', 'status_id' => 'created' ], [ 'expected_shipment_id' => $old_identity ] )['id'];
vst_assert_true( is_wp_error( $shipping::update_order_shipping_data_for_shipment( $stale_order, 'carrier', [ 'status_id' => 'delivered' ], $old_identity ) ), 'Stale order object cannot update replaced shipment' );
vst_assert_true( is_wp_error( $tracking::add_timeline_event( $stale_order, [ 'status' => 'delivered', 'expected_shipment_id' => $old_identity ] ) ), 'Stale order object cannot append predecessor event' );
vst_assert_true( is_wp_error( $identity::close_current( $stale_order, $old_identity ) ), 'Stale order object cannot cancel predecessor' );
vst_assert_same( 'created', $test_persisted[80][ $shipping::META_STATUS_ID ], 'Stale writes preserve persisted successor status' );
$identity::close_current( $fresh_order, $new_identity );
$stale_order->read_meta_data( true );
$before_create = $identity::get_current_shipment( $stale_order );
$create_action = new ReflectionMethod( $shipping, 'persist_shipment_action_result' );
$recreated = $create_action->invoke( $manual_shipping, $stale_order, 'carrier', [ 'tracking_code' => 'THIRD', 'status_id' => 'created' ], 'create', $before_create );
vst_assert_true( ! is_wp_error( $recreated ), 'Create after cancellation persists through replacement' );
vst_assert_same( $new_identity, $recreated['parent_id'], 'Create after cancellation links closed predecessor' );
vst_assert_same( 'THIRD', $test_persisted[80][ $shipping::META_TRACKING_CODE ], 'Replacement stores new provider tracking code' );

$legacy_cancel = new WC_Order( 81 );
$shipping::update_order_shipping_data( $legacy_cancel, 'carrier', [ 'tracking_code' => 'TO-CANCEL', 'status_id' => 'in_transit' ] );
$legacy_cancel_id = $identity::get_current_shipment( $legacy_cancel )['id'];
$cancel_saved = $shipping::update_order_shipping_data_for_shipment( $legacy_cancel, 'carrier', [ 'tracking_code' => '', 'status_id' => 'cancelled' ], $legacy_cancel_id );
vst_assert_true( ! is_wp_error( $cancel_saved ), 'Legacy cancellation can clear the tracking code' );
$materialized_id = $identity::get_current_shipment( $legacy_cancel )['id'];
vst_assert_true( '' !== $materialized_id && $legacy_cancel_id !== $materialized_id, 'Legacy identity is materialized before clearing its tracking code' );
$closed_id = $identity::close_current( $legacy_cancel, $legacy_cancel_id );
vst_assert_same( $materialized_id, $closed_id, 'Cleared legacy tracking code still closes the same shipment' );
vst_assert_same( $closed_id, $legacy_cancel->get_meta( $identity::META_CLOSED_ID ), 'Cancellation lifecycle marker is retained' );

$factory_order = new WC_Order( 82 );
$factory_order->save();
$test_factory_clones = true;
$shipping::update_order_shipping_data( 82, 'carrier', [ 'tracking_code' => 'FACTORY-OLD', 'status_id' => 'created' ] );
$factory_old_id = $identity::get_current_shipment( 82 )['id'];
$factory_replacement = $identity::replace_shipment( 82, 'carrier', [ 'tracking_code' => 'FACTORY-NEW', 'status_id' => 'created' ], [ 'expected_shipment_id' => $factory_old_id ] );
$tracking::add_timeline_event( 82, [ 'status' => 'in_transit', 'occurred_at' => '2026-09-25T00:00' ] );
$tracking::add_timeline_event( 82, [ 'status' => 'delivered', 'occurred_at' => '2026-09-26T00:00' ] );
$factory_events = $test_persisted[82][ $tracking::META_TIMELINE ];
$factory_bindings = $test_persisted[82][ $identity::META_EVENT_BINDINGS ];
vst_assert_same( $factory_replacement['id'], $factory_bindings[ $factory_events[1]['id'] ], 'Fresh Woo order instances persist timeline shipment binding' );
$tracking::delete_timeline_event( 82, $factory_events[1]['id'] );
vst_assert_same( 'in_transit', $test_persisted[82][ $shipping::META_STATUS_ID ], 'Deleting latest bound event restores current shipment status' );
$test_factory_clones = false;

$historical = new WC_Order( 83 );
$shipping::update_order_shipping_data( $historical, 'carrier', [ 'tracking_code' => 'HISTORICAL', 'status_id' => 'in_transit' ] );
$old_history = [ [ 'type' => 'delivery_failed', 'shipment_id' => 'old' ] ];
$historical->update_meta_data( '_yoohw_vietnam_store_tools_shipment_exception_history', $old_history );
$historical->save();
$current_id = $identity::get_current_shipment( $historical )['id'];
$identity::ensure_current_id( $historical );
vst_assert_same( $old_history, $historical->get_meta( '_yoohw_vietnam_store_tools_shipment_exception_history' ), 'Historical exception data stays inert after identity write' );
vst_assert_true( is_wp_error( $identity::assert_current( $historical, $current_id ) ), 'Materialized identity rejects stale virtual ID' );
$test_actor_allowed = false;
$active_historical_id = $identity::get_current_shipment( $historical )['id'];
vst_assert_true( is_wp_error( $identity::close_current( $historical, $active_historical_id ) ), 'Closing shipment requires order capability' );
vst_assert_same( 'in_transit', $historical->get_meta( $shipping::META_STATUS_ID ), 'Denied close preserves shipment state' );
$test_actor_allowed = true;

// Absent/no are OFF for this capability only, including existing-install histories.
$before_meta = serialize( $payment->meta );
$before_history = serialize( $reader::get_history( $payment ) );
$before_data = $reader::get_order_data( $payment );
$before_saves = $payment->saves;
$test_filters['yoohw_vietnam_store_tools_payment_evidence_sources']['disabled_bank'] = static function() { throw new RuntimeException( 'Disabled feature must not call provider' ); };
foreach ( [ null, 'no', 'invalid' ] as $value ) {
 unset( $test_options[ $payment_option ] );
 if ( null !== $value ) { $test_options[ $payment_option ] = $value; }
 vst_assert_same( false, $reader::is_enabled(), 'Absent/no/invalid payment option is OFF' );
 vst_assert_same( true, Yoohw_Vietnam_Store_Tools_Admin_Menu::is_feature_enabled( Yoohw_Vietnam_Store_Tools_Admin_Menu::OPTION_ADDRESS_FIELDS ), 'Unrelated absent option remains ON' );
 foreach ( [
  $reader::record_manual_observation( $payment, [ 'amount' => '100000', 'currency' => 'VND' ] ),
  $reader::match_manual_observation( $payment, $observation['id'] ),
  $reader::reverse_entry( $payment, $observation['id'] ),
  $reader::record_verified_evidence( $payment, 'disabled_bank', $proof ),
  $reader::record_verified_evidence( $payment, 'bank', $proof ),
 ] as $rejected ) {
  vst_assert_true( is_wp_error( $rejected ), 'Every disabled mutation returns WP_Error' );
  vst_assert_same( 'yoohw_vietnam_store_tools_payment_feature_disabled', $rejected->get_error_code(), 'Dedicated disabled error, including replay' );
 }
 vst_assert_same( $before_meta, serialize( $payment->meta ), 'OFF leaves history and transaction-owner metadata unchanged' );
 vst_assert_same( $before_history, serialize( $reader::get_history( $payment ) ), 'OFF read returns unchanged history' );
 vst_assert_same( $before_data, $reader::get_order_data( $payment ), 'OFF projection remains functional' );
 vst_assert_same( $before_saves, $payment->saves, 'OFF never saves the order' );
}
$test_options[ $payment_option ] = 'yes';
vst_assert_same( true, $reader::is_enabled(), 'Explicit yes enables payment reconciliation' );
$reenabled = $reader::record_manual_observation( $payment, [ 'amount' => '100000', 'currency' => 'VND' ] );
vst_assert_true( ! is_wp_error( $reenabled ), 'Re-enable accepts new evidence against retained history' );
// Provider callbacks can change settings: the last write boundary must recheck.
$before_meta = serialize( $payment->meta );
$test_filters['yoohw_vietnam_store_tools_payment_evidence_sources']['disabling_bank'] = static function( $order, $proof ) use ( $payment_option ) { global $test_options; $test_options[ $payment_option ] = 'no'; return $proof; };
$callback_proof = $proof; $callback_proof['transaction_id'] = 'DISABLED-IN-CALLBACK';
vst_assert_same( 'yoohw_vietnam_store_tools_payment_feature_disabled', $reader::record_verified_evidence( $payment, 'disabling_bank', $callback_proof )->get_error_code(), 'Callback disable is rejected before append' );
vst_assert_same( $before_meta, serialize( $payment->meta ), 'Callback disable writes no history or transaction owner' );
$test_options[ $payment_option ] = 'yes';

// A GHTK POST acknowledgement cannot close the shipment. A matching GET can.
$test_filters['yoohw_vietnam_store_tools_shipping_providers']['ghtk'] = [ 'id' => 'ghtk', 'name' => 'GHTK' ];
$ghtk = new WC_Order( 86 );
$shipping::update_order_shipping_data( $ghtk, 'ghtk', [ 'label_id' => 'GHTK.A', 'tracking_code' => 'GHTK.A', 'status_id' => '2' ] );
$pre_ghtk_save = $ghtk->saves;
$legacy_ghtk   = $identity::get_current_shipment( $ghtk )['id'];
$acknowledged  = [ 'status_id' => 'cancelled', 'raw_response' => [ 'action' => 'cancel', 'response' => [ 'success' => true ] ] ];
vst_assert_true( is_wp_error( $shipping::update_order_shipping_data_for_shipment( $ghtk, 'ghtk', $acknowledged, $legacy_ghtk ) ), 'GHTK POST acknowledgement cannot close a shipment' );
vst_assert_true( is_wp_error( $identity::close_current( $ghtk, $legacy_ghtk ) ), 'Direct closure cannot bypass GHTK status verification' );

$confirmed_ghtk = [
	'status_id'     => '-1',
	'label_id'      => 'GHTK.A',
	'tracking_code' => 'GHTK.A',
	'raw_response'  => [ 'action' => 'sync', 'response' => [ 'success' => true, 'order' => [ 'label_id' => 'GHTK.A', 'status' => -1 ] ] ],
];
$mismatched_ghtk = $confirmed_ghtk;
$mismatched_ghtk['raw_response']['response']['order']['label_id'] = 'GHTK.B';
vst_assert_true( is_wp_error( $shipping::update_order_shipping_data_for_shipment( $ghtk, 'ghtk', $mismatched_ghtk, $legacy_ghtk ) ), 'A different GHTK label is not cancellation evidence' );
vst_assert_same( $pre_ghtk_save, $ghtk->saves, 'Unconfirmed GHTK cancellation makes no shipment metadata write' );
vst_assert_same( '2', $ghtk->get_meta( $shipping::META_STATUS_ID ), 'Unconfirmed GHTK cancellation preserves status 2' );
vst_assert_same( $legacy_ghtk, $identity::get_current_shipment( $ghtk )['id'], 'Unconfirmed GHTK cancellation preserves the legacy identity' );

$stale_ghtk = clone $ghtk;
vst_assert_same( true, $shipping::update_order_shipping_data( $ghtk, 'ghtk', $confirmed_ghtk ), 'A matching GHTK GET closes the shipment through the legacy scheduler API' );
vst_assert_same( $pre_ghtk_save + 1, $ghtk->saves, 'GHTK status and closed identity use one WooCommerce save' );
$closed_ghtk = $identity::get_current_shipment( $ghtk );
vst_assert_same( '-1', $ghtk->get_meta( $shipping::META_STATUS_ID ), 'The persisted GHTK status is the confirmed carrier code' );
vst_assert_same( $closed_ghtk['id'], $ghtk->get_meta( $identity::META_CLOSED_ID ), 'Verified GHTK cancellation binds to the current shipment' );
$late_ghtk = $confirmed_ghtk;
$late_ghtk['status_id'] = '2';
$late_ghtk['raw_response']['response']['order']['status'] = 2;
vst_assert_true( is_wp_error( $shipping::update_order_shipping_data( $stale_ghtk, 'ghtk', $late_ghtk ) ), 'Late GHTK status 2 cannot reopen a closed shipment' );
$closed_worker = clone $ghtk;
$successor = $identity::replace_shipment( $ghtk, 'ghtk', [ 'tracking_code' => 'GHTK.A', 'label_id' => 'GHTK.A', 'status_id' => '2' ], [ 'expected_shipment_id' => $closed_ghtk['id'] ] );
vst_assert_true( ! is_wp_error( $successor ), 'A verified GHTK cancellation allows a replacement' );
vst_assert_true( is_wp_error( $shipping::update_order_shipping_data( $closed_worker, 'ghtk', $confirmed_ghtk ) ), 'A stale GHTK confirmation cannot close a replacement with the same label' );
vst_assert_same( '2', $test_persisted[86][ $shipping::META_STATUS_ID ], 'Late GHTK cancellation preserves the successor state' );

vst_finish_contract_suite( 'VST-50 domain' );
