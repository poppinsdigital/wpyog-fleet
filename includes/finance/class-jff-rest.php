<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for the Vehicle Finance module. Served from the plugin's own
 * namespace and guarded by the fleet capabilities, so the module stands on
 * its own — no companion plugin is required. Requests are authenticated by
 * the logged-in user's cookie plus the REST nonce.
 */
class JFF_REST {

	const NS = 'wpyogfleet/v1';

	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		$read  = array( $this, 'require_finance_read' );
		$entry = array( $this, 'require_finance_entry' );
		$admin = array( $this, 'require_finance_admin' );

		// Health + meta
		$this->get( '/finance/health', 'health', $read );
		$this->get( '/finance/meta', 'meta', $read );

		// §3 Vehicle setup + summary + monthly statement
		$this->get(  '/finance/vehicles/(?P<id>\d+)/setup', 'get_setup', $read );
		$this->post( '/finance/vehicles/(?P<id>\d+)/setup', 'save_setup', $admin );
		$this->get(  '/finance/vehicles/(?P<id>\d+)/summary', 'get_summary', $read );
		$this->get(  '/finance/vehicles/(?P<id>\d+)/monthly-statement', 'monthly_statement', $read );

		// §4 Owners
		$this->get(  '/finance/owners', 'list_owners', $read );
		$this->post( '/finance/owners', 'create_owner', $admin );
		$this->match( '/finance/owners/(?P<id>\d+)', 'PUT,PATCH', 'update_owner', $admin );

		// §4 Equity + capital
		$this->get(  '/finance/vehicles/(?P<id>\d+)/equity', 'get_equity', $read );
		$this->post( '/finance/vehicles/(?P<id>\d+)/equity', 'set_equity', $admin );
		$this->get(  '/finance/vehicles/(?P<id>\d+)/equity-history', 'equity_history', $read );
		$this->get(  '/finance/vehicles/(?P<id>\d+)/capital', 'list_capital', $read );
		$this->post( '/finance/vehicles/(?P<id>\d+)/capital', 'add_capital', $admin );
		$this->post( '/finance/capital/(?P<id>\d+)/void', 'void_capital', $admin );

		// §6 Expense categories + vehicle expenses
		$this->get(  '/finance/expense-categories', 'list_categories', $read );
		$this->post( '/finance/expense-categories', 'create_category', $admin );
		$this->match( '/finance/expense-categories/(?P<id>\d+)', 'PUT,PATCH', 'update_category', $admin );
		$this->get(  '/finance/vehicle-expenses', 'list_vehicle_expenses', $read );
		$this->post( '/finance/vehicle-expenses', 'create_vehicle_expense', $entry );
		$this->match( '/finance/vehicle-expenses/(?P<id>\d+)', 'PUT,PATCH', 'update_vehicle_expense', $entry );
		$this->post( '/finance/vehicle-expenses/(?P<id>\d+)/void', 'void_vehicle_expense', $entry );

		// §7 Loans + EMI ledger
		$this->get(  '/finance/vehicles/(?P<id>\d+)/loans', 'list_loans', $read );
		$this->post( '/finance/vehicles/(?P<id>\d+)/loans', 'create_loan', $admin );
		$this->match( '/finance/loans/(?P<id>\d+)', 'PUT,PATCH', 'update_loan', $admin );
		$this->get(  '/finance/loans/(?P<id>\d+)/transactions', 'list_loan_txns', $read );
		$this->post( '/finance/loans/(?P<id>\d+)/transactions', 'add_loan_txn', $entry );
		$this->post( '/finance/loan-transactions/(?P<id>\d+)/void', 'void_loan_txn', $entry );

		$withdraw = array( $this, 'require_finance_withdraw' );

		// §8 Reserves
		$this->get(  '/finance/vehicles/(?P<id>\d+)/reserves', 'list_reserves', $read );
		$this->post( '/finance/vehicles/(?P<id>\d+)/reserves', 'create_reserve', $admin );
		$this->get(  '/finance/reserves/(?P<id>\d+)/movements', 'list_reserve_movements', $read );
		$this->post( '/finance/reserves/(?P<id>\d+)/movements', 'add_reserve_movement', $entry );
		$this->post( '/finance/reserve-movements/(?P<id>\d+)/void', 'void_reserve_movement', $entry );

		// §9 RD / investments
		$this->get(  '/finance/rd', 'list_rd', $read );
		$this->post( '/finance/rd', 'create_rd', $admin );
		$this->match( '/finance/rd/(?P<id>\d+)', 'PUT,PATCH', 'update_rd', $admin );
		$this->get(  '/finance/rd/(?P<id>\d+)/allocations', 'list_rd_allocations', $read );
		$this->post( '/finance/rd/(?P<id>\d+)/allocations', 'set_rd_allocation', $admin );
		$this->get(  '/finance/rd/(?P<id>\d+)/transactions', 'list_rd_txns', $read );
		$this->post( '/finance/rd/(?P<id>\d+)/transactions', 'add_rd_txn', $entry );
		$this->post( '/finance/rd/(?P<id>\d+)/allocate-interest', 'allocate_rd_interest', $admin );
		$this->post( '/finance/rd-transactions/(?P<id>\d+)/void', 'void_rd_txn', $entry );

		// §11 Owner withdrawals
		$this->get(  '/finance/withdrawals', 'list_withdrawals', $read );
		$this->post( '/finance/vehicles/(?P<id>\d+)/withdrawals', 'add_withdrawal', $withdraw );
		$this->post( '/finance/withdrawals/(?P<id>\d+)/void', 'void_withdrawal', $withdraw );

		// §15 Closing
		$this->get(  '/finance/vehicles/(?P<id>\d+)/closings', 'list_closings', $read );
		$this->post( '/finance/vehicles/(?P<id>\d+)/close', 'close_month', $admin );
		$this->post( '/finance/vehicles/(?P<id>\d+)/reopen', 'reopen_month', $admin );

		// §6 Recurring templates
		$this->get(  '/finance/vehicles/(?P<id>\d+)/recurring', 'list_recurring', $read );
		$this->post( '/finance/vehicles/(?P<id>\d+)/recurring', 'create_recurring', $entry );
		$this->match( '/finance/recurring/(?P<id>\d+)', 'PUT,PATCH', 'update_recurring', $entry );
		$this->match( '/finance/recurring/(?P<id>\d+)', 'DELETE', 'delete_recurring', $admin );
		$this->get(  '/finance/vehicles/(?P<id>\d+)/pending-recurring', 'pending_recurring', $read );

		// §14 Consolidated owner dashboard
		$this->get(  '/finance/owners/(?P<id>\d+)/dashboard', 'owner_dashboard', $read );

		// §3 On-road price breakup + purchase funding
		$this->get(  '/finance/vehicles/(?P<id>\d+)/cost-items', 'get_cost_items', $read );
		$this->post( '/finance/vehicles/(?P<id>\d+)/cost-items', 'save_cost_items', $admin );
		$this->get(  '/finance/vehicles/(?P<id>\d+)/funding', 'get_funding', $read );

		// §7 Planned EMI schedule
		$this->get(  '/finance/loans/(?P<id>\d+)/schedule', 'get_loan_schedule', $read );
		$this->post( '/finance/loans/(?P<id>\d+)/schedule', 'build_loan_schedule', $admin );

		$this->post( '/finance/loans/(?P<id>\d+)/recalc', 'recalc_loan', $admin );

		// §14 Owner x vehicle investment matrix
		$this->get(  '/finance/investment-matrix', 'investment_matrix', $read );

		// §13 Lifetime dashboard + §18 fleet summary + exports
		$this->get(  '/finance/vehicles/(?P<id>\d+)/lifetime', 'lifetime', $read );
		$this->get(  '/finance/fleet-summary', 'fleet_summary', $read );
		$this->get(  '/finance/export', 'export', $read );
	}

	// -------------------------------------------------------------- route helpers
	private function get( $route, $cb, $perm ) {
		$this->match( $route, 'GET', $cb, $perm );
	}
	private function post( $route, $cb, $perm ) {
		$this->match( $route, 'POST', $cb, $perm );
	}
	private function match( $route, $methods, $cb, $perm ) {
		register_rest_route( self::NS, $route, array(
			'methods'             => $methods,
			'callback'            => array( $this, $cb ),
			'permission_callback' => $perm,
		) );
	}

	// -------------------------------------------------------------- permissions
	public function require_finance_read() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'jff_not_authenticated', 'Authentication required.', array( 'status' => 401 ) );
		}
		return current_user_can( 'wpyogfleet_manage' )
			? true
			: new WP_Error( 'jff_forbidden', 'You cannot view fleet finance.', array( 'status' => 403 ) );
	}
	public function require_finance_entry() {
		$r = $this->require_finance_read();
		if ( is_wp_error( $r ) ) { return $r; }
		return current_user_can( 'wpyogfleet_finance_entry' ) ? true : new WP_Error( 'jff_forbidden', 'You cannot record finance entries.', array( 'status' => 403 ) );
	}
	public function require_finance_admin() {
		$r = $this->require_finance_read();
		if ( is_wp_error( $r ) ) { return $r; }
		return current_user_can( 'wpyogfleet_finance_admin' ) ? true : new WP_Error( 'jff_forbidden', 'Restricted to finance administrators.', array( 'status' => 403 ) );
	}
	public function require_finance_withdraw() {
		$r = $this->require_finance_read();
		if ( is_wp_error( $r ) ) { return $r; }
		return current_user_can( 'wpyogfleet_finance_withdraw' ) ? true : new WP_Error( 'jff_forbidden', 'You cannot record owner withdrawals.', array( 'status' => 403 ) );
	}

	private function caps() {
		return array(
			'read'     => current_user_can( 'wpyogfleet_manage' ),
			'entry'    => current_user_can( 'wpyogfleet_finance_entry' ),
			'withdraw' => current_user_can( 'wpyogfleet_finance_withdraw' ),
			'admin'    => current_user_can( 'wpyogfleet_finance_admin' ),
		);
	}

	private function err( $e ) {
		return $e instanceof WP_Error ? $e : rest_ensure_response( $e );
	}

	// -------------------------------------------------------------- health / meta
	public function health( WP_REST_Request $r ) {
		$expected = JFF_DB::table_slugs();
		$existing = JFF_DB::existing_tables();
		return rest_ensure_response( array(
			'ok'             => count( $existing ) === count( $expected ),
			'module'         => 'jagat-fleet-finance',
			'version'        => WPYOGFLEET_VERSION,
			'db_version'     => get_option( 'wpyogfleet_finance_db_version', null ),
			'tables_total'   => count( $expected ),
			'tables_ready'   => count( $existing ),
			'tables_missing' => array_values( array_diff( $expected, $existing ) ),
			'capabilities'   => $this->caps(),
		) );
	}

	public function meta( WP_REST_Request $r ) {
		return rest_ensure_response( array(
			'capabilities' => $this->caps(),
			'owners'       => JFF_DB::get_owners( array( 'status' => 'active' ) ),
			'categories'   => JFF_DB::get_expense_categories( true ),
		) );
	}

	// -------------------------------------------------------------- setup / summary
	public function get_setup( WP_REST_Request $r ) {
		$id = absint( $r['id'] );
		return rest_ensure_response( array(
			'vehicle_id' => $id,
			'finance'    => JFF_DB::get_vehicle_finance( $id ),
			'equity'     => JFF_DB::get_equity( $id ),
			'loans'      => JFF_DB::get_loans( $id ),
		) );
	}

	public function save_setup( WP_REST_Request $r ) {
		$id = absint( $r['id'] );
		if ( ! JFF_DB::is_own_vehicle( $id ) ) {
			return new WP_Error( 'jff_not_own', 'Finance applies to company-owned vehicles only.', array( 'status' => 400 ) );
		}
		return rest_ensure_response( JFF_DB::upsert_vehicle_finance( $id, $r->get_params() ) );
	}

	public function get_summary( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_Engine::vehicle_summary( absint( $r['id'] ) ) );
	}

	public function monthly_statement( WP_REST_Request $r ) {
		$id    = absint( $r['id'] );
		$year  = (int) ( $r->get_param( 'year' ) ?: gmdate( 'Y' ) );
		$month = (int) ( $r->get_param( 'month' ) ?: gmdate( 'n' ) );
		if ( $month < 1 || $month > 12 ) {
			return new WP_Error( 'jff_invalid', 'month must be 1–12.', array( 'status' => 400 ) );
		}
		return rest_ensure_response( JFF_Engine::monthly_statement( $id, $year, $month ) );
	}

	// -------------------------------------------------------------- owners
	public function list_owners( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_owners() );
	}
	public function create_owner( WP_REST_Request $r ) {
		return $this->err( JFF_DB::insert_owner( $r->get_params() ) );
	}
	public function update_owner( WP_REST_Request $r ) {
		return $this->err( JFF_DB::update_owner( absint( $r['id'] ), $r->get_params() ) );
	}

	// -------------------------------------------------------------- equity / capital
	public function get_equity( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_equity( absint( $r['id'] ), $r->get_param( 'as_of' ) ) );
	}
	public function set_equity( WP_REST_Request $r ) {
		$allocations = $r->get_param( 'allocations' );
		$eff         = $r->get_param( 'effective_from' );
		return $this->err( JFF_DB::set_equity( absint( $r['id'] ), $allocations, $eff ) );
	}
	public function equity_history( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_equity_history( absint( $r['id'] ) ) );
	}
	public function list_capital( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_capital( absint( $r['id'] ) ) );
	}
	public function add_capital( WP_REST_Request $r ) {
		$data = $r->get_params();
		$data['vehicle_id'] = absint( $r['id'] );
		$res = JFF_DB::insert_capital( $data );
		return $res instanceof WP_Error ? $res : rest_ensure_response( array( 'id' => $res ) );
	}
	public function void_capital( WP_REST_Request $r ) {
		$lock = JFF_DB::entry_lock_error( 'jff_capital_contributions', 'txn_date', absint( $r['id'] ) );
		if ( $lock ) {
			return $lock;
		}
		return rest_ensure_response( array( 'voided' => JFF_DB::void_capital( absint( $r['id'] ), $r->get_param( 'reason' ) ) ) );
	}

	// -------------------------------------------------------------- categories / expenses
	public function list_categories( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_expense_categories( (bool) $r->get_param( 'active_only' ) ) );
	}
	public function create_category( WP_REST_Request $r ) {
		$res = JFF_DB::insert_expense_category( $r->get_param( 'name' ) );
		return $res instanceof WP_Error ? $res : rest_ensure_response( array( 'id' => $res ) );
	}
	public function update_category( WP_REST_Request $r ) {
		JFF_DB::update_expense_category( absint( $r['id'] ), $r->get_params() );
		return rest_ensure_response( array( 'ok' => true ) );
	}
	public function list_vehicle_expenses( WP_REST_Request $r ) {
		$args = array(
			'vehicle_id' => absint( $r->get_param( 'vehicle_id' ) ),
			'date_from'  => JFF_DB::valid_date( $r->get_param( 'date_from' ) ),
			'date_to'    => JFF_DB::valid_date( $r->get_param( 'date_to' ) ),
		);
		$ym = $r->get_param( 'year' );
		if ( $ym ) {
			list( $s, $e ) = JFF_DB::month_bounds( (int) $ym, (int) $r->get_param( 'month' ) );
			$args['date_from'] = $s;
			$args['date_to']   = $e;
		}
		return rest_ensure_response( JFF_DB::get_vehicle_expenses( $args ) );
	}
	public function create_vehicle_expense( WP_REST_Request $r ) {
		$res = JFF_DB::insert_vehicle_expense( $r->get_params() );
		return $res instanceof WP_Error ? $res : rest_ensure_response( array( 'id' => $res ) );
	}
	public function update_vehicle_expense( WP_REST_Request $r ) {
		$lock = JFF_DB::entry_lock_error( 'jff_vehicle_expenses', 'expense_date', absint( $r['id'] ) );
		if ( $lock ) {
			return $lock;
		}
		JFF_DB::update_vehicle_expense( absint( $r['id'] ), $r->get_params() );
		return rest_ensure_response( array( 'ok' => true ) );
	}
	public function void_vehicle_expense( WP_REST_Request $r ) {
		$lock = JFF_DB::entry_lock_error( 'jff_vehicle_expenses', 'expense_date', absint( $r['id'] ) );
		if ( $lock ) {
			return $lock;
		}
		return rest_ensure_response( array( 'voided' => JFF_DB::void_vehicle_expense( absint( $r['id'] ), $r->get_param( 'reason' ) ) ) );
	}

	// -------------------------------------------------------------- loans
	public function list_loans( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_loans( absint( $r['id'] ) ) );
	}
	public function create_loan( WP_REST_Request $r ) {
		$data = $r->get_params();
		$data['vehicle_id'] = absint( $r['id'] );
		return $this->err( JFF_DB::insert_loan( $data ) );
	}
	public function update_loan( WP_REST_Request $r ) {
		return $this->err( JFF_DB::update_loan( absint( $r['id'] ), $r->get_params() ) );
	}
	public function list_loan_txns( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_loan_transactions( array( 'loan_id' => absint( $r['id'] ) ) ) );
	}
	public function add_loan_txn( WP_REST_Request $r ) {
		$data = $r->get_params();
		$data['loan_id'] = absint( $r['id'] );
		$res = JFF_DB::insert_loan_transaction( $data );
		return $res instanceof WP_Error ? $res : rest_ensure_response( array( 'id' => $res ) );
	}
	public function void_loan_txn( WP_REST_Request $r ) {
		$lock = JFF_DB::entry_lock_error( 'jff_loan_transactions', 'txn_date', absint( $r['id'] ) );
		if ( $lock ) {
			return $lock;
		}
		return rest_ensure_response( array( 'voided' => JFF_DB::void_loan_transaction( absint( $r['id'] ), $r->get_param( 'reason' ) ) ) );
	}

	// -------------------------------------------------------------- reserves
	public function list_reserves( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_reserves( absint( $r['id'] ) ) );
	}
	public function create_reserve( WP_REST_Request $r ) {
		$data = $r->get_params();
		$data['vehicle_id'] = absint( $r['id'] );
		return $this->err( JFF_DB::insert_reserve( $data ) );
	}
	public function list_reserve_movements( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_reserve_movements( array( 'reserve_id' => absint( $r['id'] ) ) ) );
	}
	public function add_reserve_movement( WP_REST_Request $r ) {
		$data = $r->get_params();
		$data['reserve_id'] = absint( $r['id'] );
		$res = JFF_DB::add_reserve_movement( $data );
		return $res instanceof WP_Error ? $res : rest_ensure_response( array( 'id' => $res ) );
	}
	public function void_reserve_movement( WP_REST_Request $r ) {
		$lock = JFF_DB::entry_lock_error( 'jff_reserve_movements', 'txn_date', absint( $r['id'] ) );
		if ( $lock ) {
			return $lock;
		}
		return rest_ensure_response( array( 'voided' => JFF_DB::void_reserve_movement( absint( $r['id'] ), $r->get_param( 'reason' ) ) ) );
	}

	// -------------------------------------------------------------- RD
	public function list_rd( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_rd_accounts() );
	}
	public function create_rd( WP_REST_Request $r ) {
		return $this->err( JFF_DB::insert_rd_account( $r->get_params() ) );
	}
	public function update_rd( WP_REST_Request $r ) {
		return $this->err( JFF_DB::update_rd_account( absint( $r['id'] ), $r->get_params() ) );
	}
	public function list_rd_allocations( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_rd_allocations( absint( $r['id'] ) ) );
	}
	public function set_rd_allocation( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::set_rd_allocation(
			absint( $r['id'] ), absint( $r->get_param( 'vehicle_id' ) ), (float) $r->get_param( 'monthly_contribution' ) ) );
	}
	public function list_rd_txns( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_rd_transactions( array( 'rd_id' => absint( $r['id'] ) ) ) );
	}
	public function add_rd_txn( WP_REST_Request $r ) {
		$data = $r->get_params();
		$data['rd_id'] = absint( $r['id'] );
		$res = JFF_DB::insert_rd_transaction( $data );
		return $res instanceof WP_Error ? $res : rest_ensure_response( array( 'id' => $res ) );
	}
	public function void_rd_txn( WP_REST_Request $r ) {
		$lock = JFF_DB::entry_lock_error( 'jff_rd_transactions', 'txn_date', absint( $r['id'] ) );
		if ( $lock ) {
			return $lock;
		}
		return rest_ensure_response( array( 'voided' => JFF_DB::void_rd_transaction( absint( $r['id'] ), $r->get_param( 'reason' ) ) ) );
	}
	public function allocate_rd_interest( WP_REST_Request $r ) {
		$res = JFF_DB::allocate_rd_interest( absint( $r['id'] ), (float) $r->get_param( 'amount' ), $r->get_param( 'txn_date' ) );
		return $res instanceof WP_Error ? $res : rest_ensure_response( array( 'allocation' => $res ) );
	}

	// -------------------------------------------------------------- withdrawals
	public function list_withdrawals( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_withdrawals( array(
			'vehicle_id' => absint( $r->get_param( 'vehicle_id' ) ),
			'owner_id'   => absint( $r->get_param( 'owner_id' ) ),
		) ) );
	}
	public function add_withdrawal( WP_REST_Request $r ) {
		$data = $r->get_params();
		$data['vehicle_id'] = absint( $r['id'] );
		$res = JFF_DB::insert_withdrawal( $data );
		return $res instanceof WP_Error ? $res : rest_ensure_response( array( 'id' => $res ) );
	}
	public function void_withdrawal( WP_REST_Request $r ) {
		$lock = JFF_DB::entry_lock_error( 'jff_owner_withdrawals', 'txn_date', absint( $r['id'] ) );
		if ( $lock ) {
			return $lock;
		}
		return rest_ensure_response( array( 'voided' => JFF_DB::void_withdrawal( absint( $r['id'] ), $r->get_param( 'reason' ) ) ) );
	}

	// -------------------------------------------------------------- closing
	public function list_closings( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_closings( absint( $r['id'] ) ) );
	}
	public function close_month( WP_REST_Request $r ) {
		return $this->err( JFF_Engine::close_month(
			absint( $r['id'] ), (int) $r->get_param( 'year' ), (int) $r->get_param( 'month' ) ) );
	}
	public function reopen_month( WP_REST_Request $r ) {
		return $this->err( JFF_DB::reopen_closing(
			absint( $r['id'] ), (int) $r->get_param( 'year' ), (int) $r->get_param( 'month' ), $r->get_param( 'reason' ) ) );
	}

	// -------------------------------------------------------------- recurring
	public function list_recurring( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_DB::get_recurring( absint( $r['id'] ) ) );
	}
	public function create_recurring( WP_REST_Request $r ) {
		$data = $r->get_params();
		$data['vehicle_id'] = absint( $r['id'] );
		$res = JFF_DB::insert_recurring( $data );
		return $res instanceof WP_Error ? $res : rest_ensure_response( array( 'id' => $res ) );
	}
	public function update_recurring( WP_REST_Request $r ) {
		JFF_DB::update_recurring( absint( $r['id'] ), $r->get_params() );
		return rest_ensure_response( array( 'ok' => true ) );
	}
	public function delete_recurring( WP_REST_Request $r ) {
		return rest_ensure_response( array( 'deleted' => JFF_DB::delete_recurring( absint( $r['id'] ) ) ) );
	}
	public function pending_recurring( WP_REST_Request $r ) {
		$period = $r->get_param( 'period' ) ?: gmdate( 'Y-m' );
		return rest_ensure_response( JFF_DB::pending_recurring( absint( $r['id'] ), $period ) );
	}

	// -------------------------------------------------------------- owner dashboard
	public function owner_dashboard( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_Engine::owner_dashboard( absint( $r['id'] ), array(
			'vehicle_id' => absint( $r->get_param( 'vehicle_id' ) ),
			'year'       => absint( $r->get_param( 'year' ) ),
			'month'      => absint( $r->get_param( 'month' ) ),
		) ) );
	}

	// -------------------------------------------------------------- lifetime / fleet / export
	public function lifetime( WP_REST_Request $r ) {
		return rest_ensure_response( JFF_Engine::lifetime( absint( $r['id'] ) ) );
	}
	public function fleet_summary( WP_REST_Request $r ) {
		$year  = (int) ( $r->get_param( 'year' ) ?: gmdate( 'Y' ) );
		$month = (int) ( $r->get_param( 'month' ) ?: gmdate( 'n' ) );
		return rest_ensure_response( JFF_Engine::fleet_summary( $year, $month ) );
	}
	public function export( WP_REST_Request $r ) {
		$report = sanitize_text_field( $r->get_param( 'report' ) );
		$csv = JFF_Engine::export_csv( $report, array( 'vehicle_id' => absint( $r->get_param( 'vehicle_id' ) ) ) );
		if ( $csv instanceof WP_Error ) {
			return $csv;
		}
		$name = sprintf( '%s-%s.csv', $report ?: 'report', gmdate( 'Y-m-d' ) );
		return rest_ensure_response( array( 'filename' => $name, 'csv' => $csv ) );
	}

	// ---------------------------------------------- §3 cost items + funding
	public function get_cost_items( WP_REST_Request $req ) {
		$id = absint( $req['id'] );
		return rest_ensure_response( array(
			'vehicle_id'     => $id,
			'items'          => JFF_DB::get_cost_items( $id ),
			'on_road_price'  => JFF_DB::on_road_total( $id ),
			'default_labels' => JFF_DB::default_cost_labels(),
		) );
	}

	public function save_cost_items( WP_REST_Request $req ) {
		$id    = absint( $req['id'] );
		$items = $req->get_param( 'items' );
		if ( ! is_array( $items ) ) {
			return new WP_Error( 'jff_invalid', 'items must be a list.', array( 'status' => 400 ) );
		}
		$total = JFF_DB::replace_cost_items( $id, $items );
		if ( $total instanceof WP_Error ) {
			return $total;
		}
		return rest_ensure_response( array( 'vehicle_id' => $id, 'on_road_price' => $total ) );
	}

	public function get_funding( WP_REST_Request $req ) {
		return rest_ensure_response( JFF_Engine::funding( absint( $req['id'] ) ) );
	}

	// -------------------------------------------------- §7 EMI schedule
	public function get_loan_schedule( WP_REST_Request $req ) {
		return rest_ensure_response( JFF_DB::get_loan_schedule( absint( $req['id'] ) ) );
	}

	public function build_loan_schedule( WP_REST_Request $req ) {
		$id   = absint( $req['id'] );
		$rows = JFF_DB::generate_loan_schedule( $id );
		if ( $rows instanceof WP_Error ) {
			return $rows;
		}
		return rest_ensure_response( array(
			'loan_id'      => $id,
			'installments' => $rows,
			'schedule'     => JFF_DB::get_loan_schedule( $id ),
		) );
	}

	// ------------------------------------------- §14 investment matrix
	public function investment_matrix( WP_REST_Request $req ) {
		return rest_ensure_response( JFF_Engine::investment_matrix() );
	}


	public function recalc_loan( WP_REST_Request $req ) {
		$out = JFF_DB::recalc_loan_ledger( absint( $req['id'] ) );
		if ( $out instanceof WP_Error ) {
			return $out;
		}
		return rest_ensure_response( $out );
	}

}
