<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Data access for Jagat Fleet Finance.
 *
 * Golden rule: this class WRITES only to `jff_*` tables and READS `jtb_*`
 * (booking/payment/expense/vehicle) tables — never the reverse. Table names
 * are interpolated (trusted constants); every value is passed through
 * $wpdb->prepare().
 */
class JFF_DB {

	// ======================================================================
	// TABLE REGISTRY / HELPERS
	// ======================================================================

	public static function table_slugs() {
		return array(
			'jff_vehicle_finance', 'jff_owners', 'jff_vehicle_equity',
			'jff_capital_contributions', 'jff_vehicle_expenses', 'jff_expense_categories',
			'jff_vehicle_loans', 'jff_loan_transactions', 'jff_reserves',
			'jff_reserve_movements', 'jff_rd_accounts', 'jff_rd_vehicle_allocations',
			'jff_rd_transactions', 'jff_owner_withdrawals', 'jff_financial_closings',
			'jff_recurring_templates',
		);
	}

	public static function table( $slug ) {
		global $wpdb;
		return $wpdb->prefix . $slug;
	}

	public static function table_exists( $slug ) {
		global $wpdb;
		$name  = self::table( $slug );
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) );
		return $found === $name;
	}

	public static function existing_tables() {
		return array_values( array_filter( self::table_slugs(), array( __CLASS__, 'table_exists' ) ) );
	}

	public static function log( $action, $object_type, $object_id, $object_label, $details = '' ) {
		if ( class_exists( 'WPYOGFLEET_DB' ) && method_exists( 'WPYOGFLEET_DB', 'log_activity' ) ) {
			WPYOGFLEET_DB::log_activity( $action, $object_type, $object_id, $object_label, $details );
		}
	}

	private static function uid() {
		return get_current_user_id() ?: null;
	}

	/** Y-m-d or null. */
	public static function valid_date( $value ) {
		$value = sanitize_text_field( (string) $value );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return null;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $value : null;
	}

	/** First and last calendar day of a year-month, as Y-m-d. */
	public static function month_bounds( $year, $month ) {
		$start = sprintf( '%04d-%02d-01', (int) $year, (int) $month );
		$end   = gmdate( 'Y-m-t', strtotime( $start ) );
		return array( $start, $end );
	}

	private static $modes = array( 'cash', 'upi', 'bank-transfer', 'card', 'other' );

	private static function mode( $v ) {
		return in_array( $v, self::$modes, true ) ? $v : 'cash';
	}

	/** True when a vehicle exists and is company-owned (a finance profit centre). */
	public static function is_own_vehicle( $vehicle_id ) {
		global $wpdb;
		$v = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, owner_type FROM {$wpdb->prefix}jtb_vehicles WHERE id = %d", absint( $vehicle_id )
		) );
		return $v && $v->owner_type === 'own';
	}

	// ======================================================================
	// §3  VEHICLE FINANCIAL SETUP  (1:1 with jtb_vehicles)
	// ======================================================================

	public static function get_vehicle_finance( $vehicle_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}jff_vehicle_finance WHERE vehicle_id = %d", absint( $vehicle_id )
		) );
	}

	/**
	 * Partial by design: a key the caller leaves out keeps its stored value.
	 * The setup screen no longer owns purchase_price (the on-road breakup
	 * does), so a blind overwrite here would wipe the breakup total.
	 */
	public static function upsert_vehicle_finance( $vehicle_id, $data ) {
		global $wpdb;
		$vehicle_id = absint( $vehicle_id );
		$cur = self::get_vehicle_finance( $vehicle_id );

		$keep = function ( $key, $default ) use ( $data, $cur ) {
			if ( array_key_exists( $key, (array) $data ) && '' !== $data[ $key ] && null !== $data[ $key ] ) {
				return null; // caller supplied it
			}
			return $cur ? $cur->$key : $default;
		};
		$money = function ( $key ) use ( $data, $cur ) {
			if ( array_key_exists( $key, (array) $data ) && '' !== $data[ $key ] && null !== $data[ $key ] ) {
				return (float) $data[ $key ];
			}
			return $cur ? (float) $cur->$key : 0.0;
		};
		$date = function ( $key ) use ( $data, $cur ) {
			if ( array_key_exists( $key, (array) $data ) && '' !== $data[ $key ] ) {
				return self::valid_date( $data[ $key ] );
			}
			return $cur ? $cur->$key : null;
		};
		unset( $keep );

		$row = array(
			'purchase_date'            => $date( 'purchase_date' ),
			'purchase_price'           => $money( 'purchase_price' ),
			'initial_investment'       => $money( 'initial_investment' ),
			'owner_capital'            => $money( 'owner_capital' ),
			'estimated_value'          => $money( 'estimated_value' ),
			'financial_opening_date'   => $date( 'financial_opening_date' ),
			'opening_cash'             => $money( 'opening_cash' ),
			'opening_reserve'          => $money( 'opening_reserve' ),
			'opening_outstanding_loan' => $money( 'opening_outstanding_loan' ),
			'depreciation_enabled'     => array_key_exists( 'depreciation_enabled', (array) $data )
				? ( ! empty( $data['depreciation_enabled'] ) ? 1 : 0 )
				: ( $cur ? (int) $cur->depreciation_enabled : 0 ),
			'notes'                    => array_key_exists( 'notes', (array) $data )
				? sanitize_textarea_field( $data['notes'] )
				: ( $cur ? $cur->notes : '' ),
		);
		$t = $wpdb->prefix . 'jff_vehicle_finance';
		if ( $cur ) {
			$wpdb->update( $t, $row, array( 'vehicle_id' => $vehicle_id ) );
		} else {
			$row['vehicle_id'] = $vehicle_id;
			$row['created_by'] = self::uid();
			$wpdb->insert( $t, $row );
		}
		self::log( 'finance_setup_saved', 'vehicle', $vehicle_id, 'Vehicle #' . $vehicle_id );
		return self::get_vehicle_finance( $vehicle_id );
	}

	// ======================================================================
	// §4  OWNER MASTER
	// ======================================================================

	public static function get_owners( $args = array() ) {
		global $wpdb;
		$t = $wpdb->prefix . 'jff_owners';
		if ( ! empty( $args['status'] ) ) {
			return $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM {$t} WHERE status = %s ORDER BY name ASC", $args['status']
			) );
		}
		return $wpdb->get_results( "SELECT * FROM {$t} ORDER BY name ASC" );
	}

	public static function get_owner( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}jff_owners WHERE id = %d", absint( $id )
		) );
	}

	private static function sanitize_owner( $data ) {
		return array(
			'name'   => sanitize_text_field( $data['name'] ?? '' ),
			'mobile' => sanitize_text_field( $data['mobile'] ?? '' ),
			'email'  => sanitize_email( $data['email'] ?? '' ),
			'notes'  => sanitize_textarea_field( $data['notes'] ?? '' ),
			'status' => in_array( $data['status'] ?? '', array( 'active', 'inactive' ), true ) ? $data['status'] : 'active',
		);
	}

	public static function insert_owner( $data ) {
		global $wpdb;
		$row = self::sanitize_owner( $data );
		if ( '' === $row['name'] ) {
			return new WP_Error( 'jff_invalid', 'Owner name is required.', array( 'status' => 400 ) );
		}
		$row['created_by'] = self::uid();
		$wpdb->insert( $wpdb->prefix . 'jff_owners', $row );
		$id = $wpdb->insert_id;
		self::log( 'owner_created', 'owner', $id, $row['name'] );
		return self::get_owner( $id );
	}

	public static function update_owner( $id, $data ) {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'jff_owners', self::sanitize_owner( $data ), array( 'id' => absint( $id ) ) );
		self::log( 'owner_updated', 'owner', $id, sanitize_text_field( $data['name'] ?? '' ) );
		return self::get_owner( $id );
	}

	// ======================================================================
	// §4  VEHICLE EQUITY  (dated; must total 100% on any date)
	// ======================================================================

	/** Equity rows effective on $as_of (default today), with owner names. */
	public static function get_equity( $vehicle_id, $as_of = null ) {
		global $wpdb;
		$as_of = self::valid_date( $as_of ) ?: current_time( 'Y-m-d' );
		$e = $wpdb->prefix . 'jff_vehicle_equity';
		$o = $wpdb->prefix . 'jff_owners';
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT eq.*, o.name AS owner_name
			 FROM {$e} eq LEFT JOIN {$o} o ON o.id = eq.owner_id
			 WHERE eq.vehicle_id = %d AND eq.effective_from <= %s
			   AND ( eq.effective_to IS NULL OR eq.effective_to >= %s )
			 ORDER BY eq.percent DESC",
			absint( $vehicle_id ), $as_of, $as_of
		) );
	}

	public static function get_equity_history( $vehicle_id ) {
		global $wpdb;
		$e = $wpdb->prefix . 'jff_vehicle_equity';
		$o = $wpdb->prefix . 'jff_owners';
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT eq.*, o.name AS owner_name FROM {$e} eq LEFT JOIN {$o} o ON o.id = eq.owner_id
			 WHERE eq.vehicle_id = %d ORDER BY eq.effective_from DESC, eq.percent DESC",
			absint( $vehicle_id )
		) );
	}

	/**
	 * Replace the equity split for a vehicle, effective from a date. The
	 * previous split is closed (effective_to = day before), never deleted, so
	 * historical distributions stay auditable. Allocations must total 100%.
	 */
	public static function set_equity( $vehicle_id, $allocations, $effective_from ) {
		global $wpdb;
		$vehicle_id = absint( $vehicle_id );
		$eff = self::valid_date( $effective_from ) ?: current_time( 'Y-m-d' );

		$clean = array();
		$total = 0.0;
		foreach ( (array) $allocations as $a ) {
			$owner_id = absint( $a['owner_id'] ?? 0 );
			$percent  = round( (float) ( $a['percent'] ?? 0 ), 6 );
			if ( $owner_id <= 0 || $percent <= 0 ) {
				continue;
			}
			$clean[] = array( 'owner_id' => $owner_id, 'percent' => $percent );
			$total  += $percent;
		}
		if ( empty( $clean ) ) {
			return new WP_Error( 'jff_invalid', 'At least one owner with a percentage is required.', array( 'status' => 400 ) );
		}
		// Allow a tiny rounding tolerance around 100.
		if ( abs( $total - 100.0 ) > 0.01 ) {
			return new WP_Error( 'jff_equity_sum', sprintf( 'Ownership must total 100%% (got %.4f%%).', $total ), array( 'status' => 400 ) );
		}

		$e = $wpdb->prefix . 'jff_vehicle_equity';
		$wpdb->query( 'START TRANSACTION' );
		// Close any split currently open on/after the new effective date.
		$prev_day = gmdate( 'Y-m-d', strtotime( $eff . ' -1 day' ) );
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$e} SET effective_to = %s
			 WHERE vehicle_id = %d AND ( effective_to IS NULL OR effective_to >= %s ) AND effective_from < %s",
			$prev_day, $vehicle_id, $eff, $eff
		) );
		// Remove any rows that start exactly on this date (a re-save of the same day).
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$e} WHERE vehicle_id = %d AND effective_from = %s", $vehicle_id, $eff ) );

		/*
		 * A split saved with a BACKDATED effective date sits before one that
		 * already exists. The UPDATE above only closes splits that start
		 * earlier, so without this the new rows would stay open alongside the
		 * later ones and the car would read as 200% owned from that later date
		 * on. Bound the new split at the day before the next one starts; when
		 * there is no later split (the ordinary case) this is NULL and nothing
		 * about the existing behaviour changes.
		 */
		$next = $wpdb->get_var( $wpdb->prepare(
			"SELECT MIN(effective_from) FROM {$e} WHERE vehicle_id = %d AND effective_from > %s",
			$vehicle_id, $eff
		) );
		$new_to = $next ? gmdate( 'Y-m-d', strtotime( $next . ' -1 day' ) ) : null;

		foreach ( $clean as $a ) {
			$wpdb->insert( $e, array(
				'vehicle_id'     => $vehicle_id,
				'owner_id'       => $a['owner_id'],
				'percent'        => $a['percent'],
				'effective_from' => $eff,
				'effective_to'   => $new_to,
				'created_by'     => self::uid(),
			) );
		}
		$wpdb->query( 'COMMIT' );
		self::log( 'equity_set', 'vehicle', $vehicle_id, 'Vehicle #' . $vehicle_id, 'eff ' . $eff );
		return self::get_equity( $vehicle_id, $eff );
	}

	// ======================================================================
	// §4  CAPITAL CONTRIBUTIONS / ADVANCES
	// ======================================================================

	public static function get_capital( $vehicle_id ) {
		global $wpdb;
		$c = $wpdb->prefix . 'jff_capital_contributions';
		$o = $wpdb->prefix . 'jff_owners';
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT c.*, o.name AS owner_name FROM {$c} c LEFT JOIN {$o} o ON o.id = c.owner_id
			 WHERE c.vehicle_id = %d ORDER BY c.txn_date DESC, c.id DESC",
			absint( $vehicle_id )
		) );
	}

	public static function insert_capital( $data ) {
		global $wpdb;
		$row = array(
			'vehicle_id' => absint( $data['vehicle_id'] ?? 0 ),
			'owner_id'   => absint( $data['owner_id'] ?? 0 ),
			'txn_date'   => self::valid_date( $data['txn_date'] ?? '' ) ?: current_time( 'Y-m-d' ),
			'amount'     => (float) ( $data['amount'] ?? 0 ),
			'type'       => in_array( $data['type'] ?? '', array( 'capital', 'advance', 'adjustment' ), true ) ? $data['type'] : 'capital',
			'notes'      => sanitize_textarea_field( $data['notes'] ?? '' ),
			'created_by' => self::uid(),
		);
		if ( $row['vehicle_id'] <= 0 || $row['owner_id'] <= 0 ) {
			return new WP_Error( 'jff_invalid', 'Vehicle and owner are required.', array( 'status' => 400 ) );
		}
		$wpdb->insert( $wpdb->prefix . 'jff_capital_contributions', $row );
		$id = $wpdb->insert_id;
		self::log( 'capital_added', 'vehicle', $row['vehicle_id'], 'Vehicle #' . $row['vehicle_id'], $row['type'] . ' ' . $row['amount'] );
		return $id;
	}

	public static function void_capital( $id, $reason = '' ) {
		return self::void_row( 'jff_capital_contributions', $id, $reason, 'capital_voided', 'capital' );
	}

	// ======================================================================
	// §6  VEHICLE EXPENSES + CATEGORIES
	// ======================================================================

	public static function get_expense_categories( $active_only = false ) {
		global $wpdb;
		$t = $wpdb->prefix . 'jff_expense_categories';
		$sql = "SELECT * FROM {$t}";
		if ( $active_only ) {
			$sql .= ' WHERE is_active = 1';
		}
		$sql .= ' ORDER BY sort_order ASC, name ASC';
		return $wpdb->get_results( $sql );
	}

	public static function insert_expense_category( $name ) {
		global $wpdb;
		$name = sanitize_text_field( $name );
		if ( '' === $name ) {
			return new WP_Error( 'jff_invalid', 'Category name is required.', array( 'status' => 400 ) );
		}
		$t = $wpdb->prefix . 'jff_expense_categories';
		$max = (int) $wpdb->get_var( "SELECT COALESCE(MAX(sort_order),0) FROM {$t}" );
		$ok = $wpdb->insert( $t, array( 'name' => $name, 'sort_order' => $max + 1, 'is_active' => 1 ) );
		if ( false === $ok ) {
			return new WP_Error( 'jff_duplicate', 'That category already exists.', array( 'status' => 409 ) );
		}
		return $wpdb->insert_id;
	}

	public static function update_expense_category( $id, $data ) {
		global $wpdb;
		$fields = array();
		if ( isset( $data['name'] ) )      { $fields['name'] = sanitize_text_field( $data['name'] ); }
		if ( isset( $data['is_active'] ) ) { $fields['is_active'] = ! empty( $data['is_active'] ) ? 1 : 0; }
		if ( isset( $data['sort_order'] ) ){ $fields['sort_order'] = (int) $data['sort_order']; }
		if ( $fields ) {
			$wpdb->update( $wpdb->prefix . 'jff_expense_categories', $fields, array( 'id' => absint( $id ) ) );
		}
		return true;
	}

	public static function get_vehicle_expenses( $args = array() ) {
		global $wpdb;
		$t = $wpdb->prefix . 'jff_vehicle_expenses';
		$where = 'WHERE 1=1';
		$p = array();
		if ( ! empty( $args['vehicle_id'] ) ) { $where .= ' AND vehicle_id = %d'; $p[] = absint( $args['vehicle_id'] ); }
		if ( ! empty( $args['date_from'] ) )  { $where .= ' AND expense_date >= %s'; $p[] = $args['date_from']; }
		if ( ! empty( $args['date_to'] ) )    { $where .= ' AND expense_date <= %s'; $p[] = $args['date_to']; }
		if ( empty( $args['include_voided'] ) ) { $where .= ' AND is_voided = 0'; }
		$sql = "SELECT * FROM {$t} {$where} ORDER BY expense_date DESC, id DESC";
		if ( $p ) { $sql = $wpdb->prepare( $sql, $p ); }
		return $wpdb->get_results( $sql );
	}

	private static function sanitize_vehicle_expense( $data ) {
		return array(
			'vehicle_id'      => absint( $data['vehicle_id'] ?? 0 ),
			'expense_date'    => self::valid_date( $data['expense_date'] ?? '' ) ?: current_time( 'Y-m-d' ),
			'category'        => sanitize_text_field( $data['category'] ?? '' ),
			'amount'          => (float) ( $data['amount'] ?? 0 ),
			'paid_to'         => sanitize_text_field( $data['paid_to'] ?? '' ),
			'payment_mode'    => self::mode( $data['payment_mode'] ?? 'cash' ),
			'source_of_funds' => in_array( $data['source_of_funds'] ?? '', array( 'cash', 'reserve', 'owner', 'other' ), true ) ? $data['source_of_funds'] : 'cash',
			'reserve_id'      => ! empty( $data['reserve_id'] ) ? absint( $data['reserve_id'] ) : null,
			'paid_by'         => sanitize_text_field( $data['paid_by'] ?? '' ),
			'notes'           => sanitize_textarea_field( $data['notes'] ?? '' ),
			'receipt_url'     => esc_url_raw( $data['receipt_url'] ?? '' ),
		);
	}

	public static function insert_vehicle_expense( $data ) {
		global $wpdb;
		$row = self::sanitize_vehicle_expense( $data );
		if ( $row['vehicle_id'] <= 0 ) {
			return new WP_Error( 'jff_invalid', 'Vehicle is required.', array( 'status' => 400 ) );
		}
		if ( $row['amount'] <= 0 ) {
			return new WP_Error( 'jff_invalid', 'Amount must be greater than zero.', array( 'status' => 400 ) );
		}
		$row['created_by'] = self::uid();
		$wpdb->insert( $wpdb->prefix . 'jff_vehicle_expenses', $row );
		$id = $wpdb->insert_id;
		self::log( 'vehicle_expense_added', 'vehicle', $row['vehicle_id'], $row['category'], (string) $row['amount'] );
		return $id;
	}

	public static function update_vehicle_expense( $id, $data ) {
		global $wpdb;
		$row = self::sanitize_vehicle_expense( $data );
		unset( $row['vehicle_id'] ); // vehicle never changes on edit
		$wpdb->update( $wpdb->prefix . 'jff_vehicle_expenses', $row, array( 'id' => absint( $id ) ) );
		self::log( 'vehicle_expense_updated', 'vehicle_expense', $id, $row['category'] );
		return true;
	}

	public static function void_vehicle_expense( $id, $reason = '' ) {
		return self::void_row( 'jff_vehicle_expenses', $id, $reason, 'vehicle_expense_voided', 'vehicle_expense' );
	}

	// ======================================================================
	// §7  LOANS + EMI LEDGER (principal/interest split)
	// ======================================================================

	public static function get_loans( $vehicle_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}jff_vehicle_loans WHERE vehicle_id = %d ORDER BY id DESC",
			absint( $vehicle_id )
		) );
	}

	public static function get_loan( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}jff_vehicle_loans WHERE id = %d", absint( $id )
		) );
	}

	private static function sanitize_loan( $data ) {
		return array(
			'lender'               => sanitize_text_field( $data['lender'] ?? '' ),
			'loan_account_ref'     => sanitize_text_field( $data['loan_account_ref'] ?? '' ),
			'original_amount'      => (float) ( $data['original_amount'] ?? 0 ),
			'annual_interest_rate' => (float) ( $data['annual_interest_rate'] ?? 0 ),
			'tenure_months'        => absint( $data['tenure_months'] ?? 0 ),
			'emi_amount'           => (float) ( $data['emi_amount'] ?? 0 ),
			'emi_due_day'          => max( 1, min( 31, absint( $data['emi_due_day'] ?? 1 ) ) ),
			'loan_start_date'      => self::valid_date( $data['loan_start_date'] ?? '' ),
			'opening_outstanding'  => (float) ( $data['opening_outstanding'] ?? 0 ),
			'opening_balance_date' => self::valid_date( $data['opening_balance_date'] ?? '' ),
			'status'               => in_array( $data['status'] ?? '', array( 'active', 'closed' ), true ) ? $data['status'] : 'active',
			'notes'                => sanitize_textarea_field( $data['notes'] ?? '' ),
		);
	}

	public static function insert_loan( $data ) {
		global $wpdb;
		$row = self::sanitize_loan( $data );
		$row['vehicle_id'] = absint( $data['vehicle_id'] ?? 0 );
		if ( $row['vehicle_id'] <= 0 ) {
			return new WP_Error( 'jff_invalid', 'Vehicle is required.', array( 'status' => 400 ) );
		}
		$row['created_by'] = self::uid();
		$wpdb->insert( $wpdb->prefix . 'jff_vehicle_loans', $row );
		$id = $wpdb->insert_id;
		self::log( 'loan_created', 'vehicle', $row['vehicle_id'], $row['lender'] );
		return self::get_loan( $id );
	}

	public static function update_loan( $id, $data ) {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'jff_vehicle_loans', self::sanitize_loan( $data ), array( 'id' => absint( $id ) ) );
		self::log( 'loan_updated', 'loan', $id, sanitize_text_field( $data['lender'] ?? '' ) );
		// New terms change every split that follows, so replay the ledger.
		self::recalc_loan_ledger( $id );
		return self::get_loan( $id );
	}

	/** Current outstanding = latest transaction's closing balance, else opening. */
	public static function loan_outstanding( $loan_id ) {
		global $wpdb;
		$loan = self::get_loan( $loan_id );
		if ( ! $loan ) {
			return 0.0;
		}
		$t = $wpdb->prefix . 'jff_loan_transactions';
		$last = $wpdb->get_row( $wpdb->prepare(
			"SELECT closing_balance FROM {$t} WHERE loan_id = %d AND is_voided = 0 ORDER BY txn_date DESC, id DESC LIMIT 1",
			absint( $loan_id )
		) );
		return $last ? (float) $last->closing_balance : self::loan_starting_balance( $loan );
	}

	/**
	 * What the loan owed before any payment was recorded. opening_outstanding
	 * is only meaningful for a loan taken over part-way through; for a loan
	 * entered from its terms the starting balance is the amount borrowed.
	 * Falling back to 0 here made every EMI look like pure principal.
	 */
	public static function loan_starting_balance( $loan ) {
		$opening = (float) $loan->opening_outstanding;
		return $opening > 0 ? $opening : (float) $loan->original_amount;
	}

	public static function get_loan_transactions( $args = array() ) {
		global $wpdb;
		$t = $wpdb->prefix . 'jff_loan_transactions';
		$where = 'WHERE 1=1';
		$p = array();
		if ( ! empty( $args['loan_id'] ) )    { $where .= ' AND loan_id = %d'; $p[] = absint( $args['loan_id'] ); }
		if ( ! empty( $args['vehicle_id'] ) ) { $where .= ' AND vehicle_id = %d'; $p[] = absint( $args['vehicle_id'] ); }
		if ( ! empty( $args['date_from'] ) )  { $where .= ' AND txn_date >= %s'; $p[] = $args['date_from']; }
		if ( ! empty( $args['date_to'] ) )    { $where .= ' AND txn_date <= %s'; $p[] = $args['date_to']; }
		if ( empty( $args['include_voided'] ) ) { $where .= ' AND is_voided = 0'; }
		$sql = "SELECT * FROM {$t} {$where} ORDER BY txn_date DESC, id DESC";
		if ( $p ) { $sql = $wpdb->prepare( $sql, $p ); }
		return $wpdb->get_results( $sql );
	}

	/**
	 * Compute the interest/principal split for an EMI against current
	 * outstanding, using the loan's annual rate (monthly reducing balance).
	 * Returns [interest, principal, closing].
	 */
	public static function split_emi( $loan, $outstanding, $emi_amount, $extra_principal = 0.0 ) {
		$rate   = (float) $loan->annual_interest_rate;
		$interest = round( $outstanding * ( $rate / 12 / 100 ), 2 );
		if ( $interest > $emi_amount ) {
			$interest = $emi_amount; // never negative principal
		}
		$principal = round( $emi_amount - $interest, 2 );
		$closing   = round( $outstanding - $principal - (float) $extra_principal, 2 );
		if ( $closing < 0 ) {
			$closing = 0.0;
		}
		return array( $interest, $principal, $closing );
	}

	/**
	 * Post a loan transaction. For an EMI, if the split is not supplied it is
	 * derived from the current outstanding and the loan's rate. Closing balance
	 * is always recomputed so the ledger stays consistent.
	 */
	public static function insert_loan_transaction( $data ) {
		global $wpdb;
		$loan_id = absint( $data['loan_id'] ?? 0 );
		$loan    = self::get_loan( $loan_id );
		if ( ! $loan ) {
			return new WP_Error( 'jff_invalid', 'Loan not found.', array( 'status' => 404 ) );
		}
		$type = in_array( $data['type'] ?? '', array( 'emi', 'extra_principal', 'charge', 'adjustment', 'opening' ), true ) ? $data['type'] : 'emi';
		$outstanding = self::loan_outstanding( $loan_id );

		$emi       = (float) ( $data['emi_amount'] ?? 0 );
		$extra     = (float) ( $data['extra_principal'] ?? 0 );
		$charges   = (float) ( $data['charges'] ?? 0 );
		$interest  = isset( $data['interest_portion'] ) ? (float) $data['interest_portion'] : null;
		$principal = isset( $data['principal_portion'] ) ? (float) $data['principal_portion'] : null;

		if ( 'emi' === $type ) {
			if ( $emi <= 0 ) {
				$emi = (float) $loan->emi_amount;
			}
			if ( null === $interest || null === $principal ) {
				list( $interest, $principal, $closing ) = self::split_emi( $loan, $outstanding, $emi, $extra );
			} else {
				$closing = round( $outstanding - $principal - $extra, 2 );
			}
		} elseif ( 'extra_principal' === $type ) {
			$interest  = 0.0;
			$principal = 0.0;
			$closing   = round( $outstanding - $extra, 2 );
		} elseif ( 'opening' === $type ) {
			$interest = $principal = 0.0;
			$closing  = round( (float) ( $data['closing_balance'] ?? $outstanding ), 2 );
		} else { // charge / adjustment
			$interest  = (float) ( $interest ?? 0 );
			$principal = (float) ( $principal ?? 0 );
			$closing   = round( $outstanding - $principal - $extra, 2 );
		}
		if ( $closing < 0 ) { $closing = 0.0; }

		$row = array(
			'loan_id'           => $loan_id,
			'vehicle_id'        => (int) $loan->vehicle_id,
			'txn_date'          => self::valid_date( $data['txn_date'] ?? '' ) ?: current_time( 'Y-m-d' ),
			'type'              => $type,
			'emi_amount'        => $emi,
			'interest_portion'  => (float) $interest,
			'principal_portion' => (float) $principal,
			'extra_principal'   => $extra,
			'charges'           => $charges,
			'closing_balance'   => $closing,
			'payment_mode'      => self::mode( $data['payment_mode'] ?? 'cash' ),
			'notes'             => sanitize_textarea_field( $data['notes'] ?? '' ),
			'created_by'        => self::uid(),
		);
		$wpdb->insert( $wpdb->prefix . 'jff_loan_transactions', $row );
		$id = $wpdb->insert_id;
		// Auto-close the loan when it is paid off.
		if ( $closing <= 0 && $outstanding > 0 && 'active' === $loan->status ) {
			$wpdb->update( $wpdb->prefix . 'jff_vehicle_loans', array( 'status' => 'closed' ), array( 'id' => $loan_id ) );
		}
		self::log( 'loan_txn_added', 'loan', $loan_id, $loan->lender, $type . ' ' . $emi );
		return $id;
	}

	public static function void_loan_transaction( $id, $reason = '' ) {
		global $wpdb;
		$loan_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT loan_id FROM {$wpdb->prefix}jff_loan_transactions WHERE id = %d", absint( $id )
		) );
		$res = self::void_row( 'jff_loan_transactions', $id, $reason, 'loan_txn_voided', 'loan_transaction' );
		// Removing a payment shifts every balance after it.
		if ( $loan_id && ! ( $res instanceof WP_Error ) ) {
			self::recalc_loan_ledger( $loan_id );
		}
		return $res;
	}

	// ======================================================================
	// §5  REVENUE INTEGRATION  (READ-ONLY from jtb_* booking data)
	// ======================================================================

	/**
	 * Revenue, collections and direct trip expenses for one own-fleet vehicle
	 * in one month. Decisions locked in the phase plan:
	 *  - revenue earned = pre-GST fare, recognised by trip start_date, cancelled
	 *    and soft-deleted bookings excluded (GST is a pass-through, not revenue);
	 *  - cash collected = non-voided payments by payment_date (advance already a
	 *    payment row, so never double-counted);
	 *  - trip expenses = non-voided booking expenses by expense_date.
	 */
	public static function vehicle_revenue( $vehicle_id, $year, $month ) {
		global $wpdb;
		list( $s, $e ) = self::month_bounds( $year, $month );
		$vehicle_id = absint( $vehicle_id );
		$bt = $wpdb->prefix . 'jtb_bookings';
		$pt = $wpdb->prefix . 'jtb_payments';
		$et = $wpdb->prefix . 'jtb_expenses';

		$rev = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) AS trips,
			        COALESCE(SUM(booking_amount),0) AS revenue_ex_gst,
			        COALESCE(SUM(gst_amount),0)     AS gst,
			        COALESCE(SUM(booking_amount + gst_amount),0) AS revenue_incl_gst
			 FROM {$bt}
			 WHERE vehicle_id = %d AND is_deleted = 0 AND status <> 'cancelled'
			   AND DATE(start_date) BETWEEN %s AND %s",
			$vehicle_id, $s, $e
		) );

		$cash = (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(p.amount),0) FROM {$pt} p
			 INNER JOIN {$bt} b ON b.id = p.booking_id
			 WHERE b.vehicle_id = %d AND b.is_deleted = 0 AND p.is_voided = 0
			   AND DATE(p.payment_date) BETWEEN %s AND %s",
			$vehicle_id, $s, $e
		) );

		$trip_exp = (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(x.amount),0) FROM {$et} x
			 INNER JOIN {$bt} b ON b.id = x.booking_id
			 WHERE b.vehicle_id = %d AND b.is_deleted = 0 AND x.is_voided = 0
			   AND DATE(x.expense_date) BETWEEN %s AND %s",
			$vehicle_id, $s, $e
		) );

		return array(
			'trips'            => (int) ( $rev->trips ?? 0 ),
			'revenue'          => (float) ( $rev->revenue_ex_gst ?? 0 ),   // accrual, ex-GST
			'gst'              => (float) ( $rev->gst ?? 0 ),
			'revenue_incl_gst' => (float) ( $rev->revenue_incl_gst ?? 0 ),
			'cash_collected'   => $cash,
			'trip_expenses'    => $trip_exp,
		);
	}

	/**
	 * Non-voided monthly vehicle expenses for a vehicle+month.
	 *
	 * [$cash_only] excludes reserve- and owner-funded expenses: those are a cost
	 * for profit but did not consume current-month vehicle cash (the reserve was
	 * funded earlier, or an owner paid directly), so the cash-flow view omits
	 * them to avoid double-counting.
	 */
	public static function vehicle_expenses_total( $vehicle_id, $year, $month, $cash_only = false ) {
		global $wpdb;
		list( $s, $e ) = self::month_bounds( $year, $month );
		$t = $wpdb->prefix . 'jff_vehicle_expenses';
		$extra = $cash_only ? " AND source_of_funds NOT IN ('reserve','owner')" : '';
		return (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(amount),0) FROM {$t}
			 WHERE vehicle_id = %d AND is_voided = 0 AND expense_date BETWEEN %s AND %s{$extra}",
			absint( $vehicle_id ), $s, $e
		) );
	}

	/** Total capital contributed by an owner on a vehicle (non-voided). */
	public static function capital_total( $vehicle_id, $owner_id ) {
		global $wpdb;
		$t = $wpdb->prefix . 'jff_capital_contributions';
		return round( (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(amount),0) FROM {$t} WHERE vehicle_id = %d AND owner_id = %d AND is_voided = 0 AND type <> 'adjustment'",
			absint( $vehicle_id ), absint( $owner_id )
		) ), 2 );
	}

	/** Every vehicle in which an owner currently holds equity. */
	public static function owner_vehicles( $owner_id ) {
		global $wpdb;
		$e = $wpdb->prefix . 'jff_vehicle_equity';
		return $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT vehicle_id FROM {$e} WHERE owner_id = %d", absint( $owner_id )
		) );
	}

	/** Loan interest, principal and EMI paid for a vehicle+month. */
	public static function loan_month_totals( $vehicle_id, $year, $month ) {
		global $wpdb;
		list( $s, $e ) = self::month_bounds( $year, $month );
		$t = $wpdb->prefix . 'jff_loan_transactions';
		$r = $wpdb->get_row( $wpdb->prepare(
			"SELECT COALESCE(SUM(interest_portion),0) AS interest,
			        COALESCE(SUM(principal_portion + extra_principal),0) AS principal,
			        COALESCE(SUM(emi_amount + extra_principal + charges),0) AS cash_out
			 FROM {$t}
			 WHERE vehicle_id = %d AND is_voided = 0 AND txn_date BETWEEN %s AND %s",
			absint( $vehicle_id ), $s, $e
		) );
		return array(
			'interest'  => (float) ( $r->interest ?? 0 ),
			'principal' => (float) ( $r->principal ?? 0 ),
			'cash_out'  => (float) ( $r->cash_out ?? 0 ),
		);
	}

	// ======================================================================
	// §8  CASH RESERVES
	// ======================================================================

	public static function get_reserves( $vehicle_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}jff_reserves WHERE vehicle_id = %d ORDER BY id ASC",
			absint( $vehicle_id )
		) );
		foreach ( $rows as $r ) {
			$r->balance = self::reserve_balance( $r->id );
		}
		return $rows;
	}

	public static function get_reserve( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}jff_reserves WHERE id = %d", absint( $id )
		) );
	}

	public static function insert_reserve( $data ) {
		global $wpdb;
		$row = array(
			'vehicle_id'      => absint( $data['vehicle_id'] ?? 0 ),
			'name'            => sanitize_text_field( $data['name'] ?? 'General' ),
			'opening_balance' => (float) ( $data['opening_balance'] ?? 0 ),
			'balance'         => (float) ( $data['opening_balance'] ?? 0 ),
			'created_by'      => self::uid(),
		);
		if ( $row['vehicle_id'] <= 0 ) {
			return new WP_Error( 'jff_invalid', 'Vehicle is required.', array( 'status' => 400 ) );
		}
		$wpdb->insert( $wpdb->prefix . 'jff_reserves', $row );
		$id = $wpdb->insert_id;
		self::log( 'reserve_created', 'vehicle', $row['vehicle_id'], $row['name'] );
		return self::get_reserve( $id );
	}

	/** Balance = opening + allocations − releases − reserve-funded spends. */
	public static function reserve_balance( $reserve_id ) {
		global $wpdb;
		$res = self::get_reserve( $reserve_id );
		if ( ! $res ) {
			return 0.0;
		}
		$m = $wpdb->prefix . 'jff_reserve_movements';
		$sum = (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(CASE type WHEN 'allocate' THEN amount ELSE -amount END),0)
			 FROM {$m} WHERE reserve_id = %d AND is_voided = 0",
			absint( $reserve_id )
		) );
		return round( (float) $res->opening_balance + $sum, 2 );
	}

	public static function get_reserve_movements( $args = array() ) {
		global $wpdb;
		$t = $wpdb->prefix . 'jff_reserve_movements';
		$where = 'WHERE is_voided = 0';
		$p = array();
		if ( ! empty( $args['reserve_id'] ) ) { $where .= ' AND reserve_id = %d'; $p[] = absint( $args['reserve_id'] ); }
		if ( ! empty( $args['vehicle_id'] ) ) { $where .= ' AND vehicle_id = %d'; $p[] = absint( $args['vehicle_id'] ); }
		if ( ! empty( $args['date_from'] ) )  { $where .= ' AND txn_date >= %s'; $p[] = $args['date_from']; }
		if ( ! empty( $args['date_to'] ) )    { $where .= ' AND txn_date <= %s'; $p[] = $args['date_to']; }
		$sql = "SELECT * FROM {$t} {$where} ORDER BY txn_date DESC, id DESC";
		if ( $p ) { $sql = $wpdb->prepare( $sql, $p ); }
		return $wpdb->get_results( $sql );
	}

	public static function add_reserve_movement( $data ) {
		global $wpdb;
		$reserve = self::get_reserve( absint( $data['reserve_id'] ?? 0 ) );
		if ( ! $reserve ) {
			return new WP_Error( 'jff_invalid', 'Reserve not found.', array( 'status' => 404 ) );
		}
		$type = in_array( $data['type'] ?? '', array( 'allocate', 'release', 'spend' ), true ) ? $data['type'] : 'allocate';
		$amount = (float) ( $data['amount'] ?? 0 );
		if ( $amount <= 0 ) {
			return new WP_Error( 'jff_invalid', 'Amount must be greater than zero.', array( 'status' => 400 ) );
		}
		if ( ( 'release' === $type || 'spend' === $type ) && $amount > self::reserve_balance( $reserve->id ) + 0.001 ) {
			return new WP_Error( 'jff_reserve_short', 'Amount exceeds the reserve balance.', array( 'status' => 400 ) );
		}
		$row = array(
			'reserve_id'        => (int) $reserve->id,
			'vehicle_id'        => (int) $reserve->vehicle_id,
			'txn_date'          => self::valid_date( $data['txn_date'] ?? '' ) ?: current_time( 'Y-m-d' ),
			'type'              => $type,
			'amount'            => $amount,
			'linked_expense_id' => ! empty( $data['linked_expense_id'] ) ? absint( $data['linked_expense_id'] ) : null,
			'notes'             => sanitize_textarea_field( $data['notes'] ?? '' ),
			'created_by'        => self::uid(),
		);
		$wpdb->insert( $wpdb->prefix . 'jff_reserve_movements', $row );
		$id = $wpdb->insert_id;
		$wpdb->update( $wpdb->prefix . 'jff_reserves', array( 'balance' => self::reserve_balance( $reserve->id ) ), array( 'id' => (int) $reserve->id ) );
		self::log( 'reserve_movement', 'reserve', $reserve->id, $reserve->name, $type . ' ' . $amount );
		return $id;
	}

	public static function void_reserve_movement( $id, $reason = '' ) {
		return self::void_row( 'jff_reserve_movements', $id, $reason, 'reserve_movement_voided', 'reserve_movement' );
	}

	/** Allocated / released totals for a vehicle+month (distribution inputs). */
	public static function reserve_month_totals( $vehicle_id, $year, $month ) {
		global $wpdb;
		list( $s, $e ) = self::month_bounds( $year, $month );
		$m = $wpdb->prefix . 'jff_reserve_movements';
		$r = $wpdb->get_row( $wpdb->prepare(
			"SELECT COALESCE(SUM(CASE WHEN type='allocate' THEN amount ELSE 0 END),0) AS allocated,
			        COALESCE(SUM(CASE WHEN type='release'  THEN amount ELSE 0 END),0) AS released,
			        COALESCE(SUM(CASE WHEN type='spend'    THEN amount ELSE 0 END),0) AS spent
			 FROM {$m} WHERE vehicle_id = %d AND is_voided = 0 AND txn_date BETWEEN %s AND %s",
			absint( $vehicle_id ), $s, $e
		) );
		return array(
			'allocated' => (float) ( $r->allocated ?? 0 ),
			'released'  => (float) ( $r->released ?? 0 ),
			'spent'     => (float) ( $r->spent ?? 0 ),
		);
	}

	public static function reserve_total_balance( $vehicle_id ) {
		$total = 0.0;
		foreach ( self::get_reserves( $vehicle_id ) as $r ) {
			$total += (float) $r->balance;
		}
		return round( $total, 2 );
	}

	// ======================================================================
	// §9  RD / SHARED INVESTMENTS
	// ======================================================================

	public static function get_rd_accounts( $args = array() ) {
		global $wpdb;
		$t = $wpdb->prefix . 'jff_rd_accounts';
		if ( ! empty( $args['status'] ) ) {
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status = %s ORDER BY name ASC", $args['status'] ) );
		}
		return $wpdb->get_results( "SELECT * FROM {$t} ORDER BY name ASC" );
	}

	public static function get_rd_account( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}jff_rd_accounts WHERE id = %d", absint( $id ) ) );
	}

	private static function sanitize_rd( $data ) {
		return array(
			'bank'            => sanitize_text_field( $data['bank'] ?? '' ),
			'name'            => sanitize_text_field( $data['name'] ?? '' ),
			'reference'       => sanitize_text_field( $data['reference'] ?? '' ),
			'start_date'      => self::valid_date( $data['start_date'] ?? '' ),
			'expected_amount' => (float) ( $data['expected_amount'] ?? 0 ),
			'frequency'       => in_array( $data['frequency'] ?? '', array( 'monthly', 'quarterly', 'other' ), true ) ? $data['frequency'] : 'monthly',
			'maturity_date'   => self::valid_date( $data['maturity_date'] ?? '' ),
			'interest_rate'   => (float) ( $data['interest_rate'] ?? 0 ),
			'is_shared'       => ! empty( $data['is_shared'] ) ? 1 : 0,
			'status'          => in_array( $data['status'] ?? '', array( 'active', 'matured', 'closed' ), true ) ? $data['status'] : 'active',
			'notes'           => sanitize_textarea_field( $data['notes'] ?? '' ),
		);
	}

	public static function insert_rd_account( $data ) {
		global $wpdb;
		$row = self::sanitize_rd( $data );
		if ( '' === $row['name'] ) {
			return new WP_Error( 'jff_invalid', 'RD name is required.', array( 'status' => 400 ) );
		}
		$row['created_by'] = self::uid();
		$wpdb->insert( $wpdb->prefix . 'jff_rd_accounts', $row );
		$id = $wpdb->insert_id;
		self::log( 'rd_created', 'rd', $id, $row['name'] );
		return self::get_rd_account( $id );
	}

	public static function update_rd_account( $id, $data ) {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'jff_rd_accounts', self::sanitize_rd( $data ), array( 'id' => absint( $id ) ) );
		return self::get_rd_account( $id );
	}

	public static function get_rd_allocations( $rd_id ) {
		global $wpdb;
		$a = $wpdb->prefix . 'jff_rd_vehicle_allocations';
		$v = $wpdb->prefix . 'jtb_vehicles';
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT al.*, ve.vehicle_name FROM {$a} al LEFT JOIN {$v} ve ON ve.id = al.vehicle_id
			 WHERE al.rd_id = %d ORDER BY al.id ASC",
			absint( $rd_id )
		) );
	}

	public static function set_rd_allocation( $rd_id, $vehicle_id, $monthly ) {
		global $wpdb;
		$a = $wpdb->prefix . 'jff_rd_vehicle_allocations';
		$rd_id = absint( $rd_id );
		$vehicle_id = absint( $vehicle_id );
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$a} WHERE rd_id = %d AND vehicle_id = %d", $rd_id, $vehicle_id ) );
		if ( $exists ) {
			$wpdb->update( $a, array( 'monthly_contribution' => (float) $monthly ), array( 'id' => (int) $exists ) );
		} else {
			$wpdb->insert( $a, array( 'rd_id' => $rd_id, 'vehicle_id' => $vehicle_id, 'monthly_contribution' => (float) $monthly ) );
		}
		return self::get_rd_allocations( $rd_id );
	}

	public static function get_rd_transactions( $args = array() ) {
		global $wpdb;
		$t = $wpdb->prefix . 'jff_rd_transactions';
		$where = 'WHERE is_voided = 0';
		$p = array();
		if ( ! empty( $args['rd_id'] ) )      { $where .= ' AND rd_id = %d'; $p[] = absint( $args['rd_id'] ); }
		if ( ! empty( $args['vehicle_id'] ) ) { $where .= ' AND vehicle_id = %d'; $p[] = absint( $args['vehicle_id'] ); }
		if ( ! empty( $args['date_from'] ) )  { $where .= ' AND txn_date >= %s'; $p[] = $args['date_from']; }
		if ( ! empty( $args['date_to'] ) )    { $where .= ' AND txn_date <= %s'; $p[] = $args['date_to']; }
		$sql = "SELECT * FROM {$t} {$where} ORDER BY txn_date DESC, id DESC";
		if ( $p ) { $sql = $wpdb->prepare( $sql, $p ); }
		return $wpdb->get_results( $sql );
	}

	private static $rd_types = array( 'contribution', 'withdrawal', 'interest', 'maturity', 'transfer', 'adjustment' );

	public static function insert_rd_transaction( $data ) {
		global $wpdb;
		$rd = self::get_rd_account( absint( $data['rd_id'] ?? 0 ) );
		if ( ! $rd ) {
			return new WP_Error( 'jff_invalid', 'RD account not found.', array( 'status' => 404 ) );
		}
		$row = array(
			'rd_id'      => (int) $rd->id,
			'vehicle_id' => ! empty( $data['vehicle_id'] ) ? absint( $data['vehicle_id'] ) : null,
			'txn_date'   => self::valid_date( $data['txn_date'] ?? '' ) ?: current_time( 'Y-m-d' ),
			'type'       => in_array( $data['type'] ?? '', self::$rd_types, true ) ? $data['type'] : 'contribution',
			'amount'     => (float) ( $data['amount'] ?? 0 ),
			'notes'      => sanitize_textarea_field( $data['notes'] ?? '' ),
			'created_by' => self::uid(),
		);
		$wpdb->insert( $wpdb->prefix . 'jff_rd_transactions', $row );
		$id = $wpdb->insert_id;
		$wpdb->update( $wpdb->prefix . 'jff_rd_accounts', array( 'current_balance' => self::rd_total_balance( $rd->id ) ), array( 'id' => (int) $rd->id ) );
		self::log( 'rd_txn', 'rd', $rd->id, $rd->name, $row['type'] . ' ' . $row['amount'] );
		return $id;
	}

	public static function void_rd_transaction( $id, $reason = '' ) {
		return self::void_row( 'jff_rd_transactions', $id, $reason, 'rd_txn_voided', 'rd_transaction' );
	}

	/**
	 * Attribute a shared-RD interest credit to its vehicles by contributed
	 * balance (contribution-weighted). Inserts one interest transaction per
	 * vehicle; the parts sum exactly to the credited amount.
	 */
	public static function allocate_rd_interest( $rd_id, $amount, $date = null ) {
		global $wpdb;
		$rd = self::get_rd_account( absint( $rd_id ) );
		if ( ! $rd ) {
			return new WP_Error( 'jff_invalid', 'RD account not found.', array( 'status' => 404 ) );
		}
		$amount = (float) $amount;
		if ( $amount == 0.0 ) {
			return new WP_Error( 'jff_invalid', 'Interest amount is required.', array( 'status' => 400 ) );
		}
		$date = self::valid_date( $date ) ?: current_time( 'Y-m-d' );

		// Vehicles that have ever contributed to this RD.
		$t = $wpdb->prefix . 'jff_rd_transactions';
		$vids = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT vehicle_id FROM {$t} WHERE rd_id = %d AND vehicle_id IS NOT NULL AND is_voided = 0",
			(int) $rd->id
		) );
		$weights = array();
		foreach ( $vids as $vid ) {
			$bal = self::rd_vehicle_balance( $rd->id, $vid );
			if ( $bal > 0 ) { $weights[ (int) $vid ] = $bal; }
		}
		if ( empty( $weights ) ) {
			return new WP_Error( 'jff_no_contrib', 'No vehicle contributions to attribute interest to.', array( 'status' => 400 ) );
		}
		$split = JFF_Engine::split_by_weight( $amount, $weights );
		foreach ( $split as $vid => $share ) {
			if ( $share == 0.0 ) { continue; }
			$wpdb->insert( $t, array(
				'rd_id'      => (int) $rd->id,
				'vehicle_id' => (int) $vid,
				'txn_date'   => $date,
				'type'       => 'interest',
				'amount'     => $share,
				'notes'      => 'Interest (contribution-weighted)',
				'created_by' => self::uid(),
			) );
		}
		$wpdb->update( $wpdb->prefix . 'jff_rd_accounts', array( 'current_balance' => self::rd_total_balance( $rd->id ) ), array( 'id' => (int) $rd->id ) );
		self::log( 'rd_interest_allocated', 'rd', $rd->id, $rd->name, (string) $amount );
		return $split;
	}

	private static function rd_signed_sum_sql() {
		return "COALESCE(SUM(CASE WHEN type IN ('contribution','interest','adjustment') THEN amount ELSE -amount END),0)";
	}

	/** A single vehicle's net invested balance in an RD. */
	public static function rd_vehicle_balance( $rd_id, $vehicle_id ) {
		global $wpdb;
		$t = $wpdb->prefix . 'jff_rd_transactions';
		return round( (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT " . self::rd_signed_sum_sql() . " FROM {$t} WHERE rd_id = %d AND vehicle_id = %d AND is_voided = 0",
			absint( $rd_id ), absint( $vehicle_id )
		) ), 2 );
	}

	/** Bank-level RD balance (all vehicles + any unallocated rows). */
	public static function rd_total_balance( $rd_id ) {
		global $wpdb;
		$t = $wpdb->prefix . 'jff_rd_transactions';
		return round( (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT " . self::rd_signed_sum_sql() . " FROM {$t} WHERE rd_id = %d AND is_voided = 0",
			absint( $rd_id )
		) ), 2 );
	}

	/** A vehicle's total RD/investment balance across every RD it is in. */
	public static function rd_vehicle_total( $vehicle_id ) {
		global $wpdb;
		$t = $wpdb->prefix . 'jff_rd_transactions';
		return round( (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT " . self::rd_signed_sum_sql() . " FROM {$t} WHERE vehicle_id = %d AND is_voided = 0",
			absint( $vehicle_id )
		) ), 2 );
	}

	/** Net RD cash out for a vehicle+month (contributions − money returned). */
	public static function rd_month_contrib( $vehicle_id, $year, $month ) {
		global $wpdb;
		list( $s, $e ) = self::month_bounds( $year, $month );
		$t = $wpdb->prefix . 'jff_rd_transactions';
		return round( (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(CASE WHEN type='contribution' THEN amount
			                          WHEN type IN ('withdrawal','maturity','transfer') THEN -amount
			                          ELSE 0 END),0)
			 FROM {$t} WHERE vehicle_id = %d AND is_voided = 0 AND txn_date BETWEEN %s AND %s",
			absint( $vehicle_id ), $s, $e
		) ), 2 );
	}

	// ======================================================================
	// §11  OWNER WITHDRAWALS
	// ======================================================================

	public static function get_withdrawals( $args = array() ) {
		global $wpdb;
		$w = $wpdb->prefix . 'jff_owner_withdrawals';
		$o = $wpdb->prefix . 'jff_owners';
		$where = 'WHERE wd.is_voided = 0';
		$p = array();
		if ( ! empty( $args['vehicle_id'] ) ) { $where .= ' AND wd.vehicle_id = %d'; $p[] = absint( $args['vehicle_id'] ); }
		if ( ! empty( $args['owner_id'] ) )   { $where .= ' AND wd.owner_id = %d'; $p[] = absint( $args['owner_id'] ); }
		if ( ! empty( $args['date_from'] ) )  { $where .= ' AND wd.txn_date >= %s'; $p[] = $args['date_from']; }
		if ( ! empty( $args['date_to'] ) )    { $where .= ' AND wd.txn_date <= %s'; $p[] = $args['date_to']; }
		$sql = "SELECT wd.*, o.name AS owner_name FROM {$w} wd LEFT JOIN {$o} o ON o.id = wd.owner_id {$where} ORDER BY wd.txn_date DESC, wd.id DESC";
		if ( $p ) { $sql = $wpdb->prepare( $sql, $p ); }
		return $wpdb->get_results( $sql );
	}

	public static function insert_withdrawal( $data ) {
		global $wpdb;
		$row = array(
			'vehicle_id'   => absint( $data['vehicle_id'] ?? 0 ),
			'owner_id'     => absint( $data['owner_id'] ?? 0 ),
			'txn_date'     => self::valid_date( $data['txn_date'] ?? '' ) ?: current_time( 'Y-m-d' ),
			'amount'       => (float) ( $data['amount'] ?? 0 ),
			'payment_mode' => self::mode( $data['payment_mode'] ?? 'cash' ),
			'type'         => in_array( $data['type'] ?? '', array( 'withdrawal', 'advance', 'adjustment' ), true ) ? $data['type'] : 'withdrawal',
			'notes'        => sanitize_textarea_field( $data['notes'] ?? '' ),
			'created_by'   => self::uid(),
		);
		if ( $row['vehicle_id'] <= 0 || $row['owner_id'] <= 0 || $row['amount'] <= 0 ) {
			return new WP_Error( 'jff_invalid', 'Vehicle, owner and amount are required.', array( 'status' => 400 ) );
		}
		// §11 Guard: a plain withdrawal cannot exceed the owner's available
		// (unwithdrawn) entitlement. An 'advance' is the explicit exception.
		if ( 'withdrawal' === $row['type'] ) {
			$available = round(
				self::closed_entitlement_total( $row['vehicle_id'], $row['owner_id'] )
				- self::withdrawals_total( $row['vehicle_id'], $row['owner_id'] ),
				2
			);
			if ( $row['amount'] > $available + 0.001 ) {
				return new WP_Error(
					'jff_over_withdraw',
					sprintf(
						'Withdrawal exceeds available entitlement (%s). Record it as an advance to override.',
						number_format( max( 0, $available ), 2 )
					),
					array( 'status' => 400 )
				);
			}
		}
		$wpdb->insert( $wpdb->prefix . 'jff_owner_withdrawals', $row );
		$id = $wpdb->insert_id;
		self::log( 'owner_withdrawal', 'vehicle', $row['vehicle_id'], 'Owner #' . $row['owner_id'], (string) $row['amount'] );
		return $id;
	}

	public static function void_withdrawal( $id, $reason = '' ) {
		return self::void_row( 'jff_owner_withdrawals', $id, $reason, 'withdrawal_voided', 'owner_withdrawal' );
	}

	/** Owner withdrawals for a vehicle within a date range (inclusive). */
	public static function withdrawals_in_range( $vehicle_id, $owner_id, $from = null, $to = null ) {
		global $wpdb;
		$w = $wpdb->prefix . 'jff_owner_withdrawals';
		$sql = "SELECT COALESCE(SUM(amount),0) FROM {$w} WHERE vehicle_id = %d AND owner_id = %d AND is_voided = 0 AND type <> 'adjustment'";
		$p = array( absint( $vehicle_id ), absint( $owner_id ) );
		if ( $from ) { $sql .= ' AND txn_date >= %s'; $p[] = $from; }
		if ( $to )   { $sql .= ' AND txn_date <= %s'; $p[] = $to; }
		return round( (float) $wpdb->get_var( $wpdb->prepare( $sql, $p ) ), 2 );
	}

	/** Total withdrawals for an owner on a vehicle (optionally up to a date). */
	public static function withdrawals_total( $vehicle_id, $owner_id, $up_to = null ) {
		global $wpdb;
		$w = $wpdb->prefix . 'jff_owner_withdrawals';
		$sql = "SELECT COALESCE(SUM(amount),0) FROM {$w} WHERE vehicle_id = %d AND owner_id = %d AND is_voided = 0 AND type <> 'adjustment'";
		$p = array( absint( $vehicle_id ), absint( $owner_id ) );
		if ( $up_to ) { $sql .= ' AND txn_date <= %s'; $p[] = $up_to; }
		return round( (float) $wpdb->get_var( $wpdb->prepare( $sql, $p ) ), 2 );
	}

	// ======================================================================
	// §15  MONTHLY CLOSING
	// ======================================================================

	public static function get_closing( $vehicle_id, $year, $month ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}jff_financial_closings WHERE vehicle_id = %d AND period_year = %d AND period_month = %d",
			absint( $vehicle_id ), (int) $year, (int) $month
		) );
	}

	/**
	 * Guard for editing or voiding a single ledger row.
	 *
	 * Closing a month freezes each owner's entitlement as a JSON snapshot, so
	 * a figure changed afterwards would not move that snapshot: the statement
	 * and the money actually owed would quietly disagree. Reopening the month
	 * is the supported way to correct a finalised period, so point there
	 * rather than silently letting the edit through.
	 *
	 * @param string $slug     Table slug, without the wpdb prefix.
	 * @param string $date_col The row's date column.
	 * @param int    $id       Row id.
	 * @return WP_Error|false  WP_Error when the row is missing or its month is
	 *                         closed; false when the edit may proceed.
	 */
	public static function entry_lock_error( $slug, $date_col, $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT vehicle_id, {$date_col} AS d FROM {$wpdb->prefix}{$slug} WHERE id = %d",
			absint( $id )
		) );
		if ( ! $row ) {
			return new WP_Error( 'jff_not_found', __( 'That entry no longer exists.', 'wpyog-fleet' ), array( 'status' => 404 ) );
		}
		if ( empty( $row->vehicle_id ) || empty( $row->d ) ) {
			return false; // Nothing to tie it to a period; leave it editable.
		}
		$ts = strtotime( $row->d );
		if ( ! $ts ) {
			return false;
		}
		$closing = self::get_closing( $row->vehicle_id, (int) gmdate( 'Y', $ts ), (int) gmdate( 'n', $ts ) );
		if ( $closing ) {
			return new WP_Error(
				'jff_month_closed',
				sprintf(
					/* translators: %s: month and year, e.g. "November 2026". */
					__( '%s is closed. Reopen the month before changing this entry.', 'wpyog-fleet' ),
					gmdate( 'F Y', $ts )
				),
				array( 'status' => 409 )
			);
		}
		return false;
	}

	public static function get_closings( $vehicle_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}jff_financial_closings WHERE vehicle_id = %d ORDER BY period_year DESC, period_month DESC",
			absint( $vehicle_id )
		) );
	}

	public static function is_period_closed( $vehicle_id, $year, $month ) {
		$c = self::get_closing( $vehicle_id, $year, $month );
		return $c && $c->status === 'closed';
	}

	/** Write (or replace) a closing snapshot and mark it closed. */
	public static function save_closing( $vehicle_id, $year, $month, $fields, $snapshot ) {
		global $wpdb;
		$t = $wpdb->prefix . 'jff_financial_closings';
		$existing = self::get_closing( $vehicle_id, $year, $month );
		$row = array_merge( $fields, array(
			'vehicle_id'   => absint( $vehicle_id ),
			'period_year'  => (int) $year,
			'period_month' => (int) $month,
			'status'       => 'closed',
			'snapshot'     => wp_json_encode( $snapshot ),
			'closed_by'    => self::uid(),
			'closed_at'    => current_time( 'mysql' ),
		) );
		if ( $existing ) {
			$wpdb->update( $t, $row, array( 'id' => (int) $existing->id ) );
		} else {
			$wpdb->insert( $t, $row );
		}
		self::log( 'month_closed', 'vehicle', $vehicle_id, 'Vehicle #' . $vehicle_id, sprintf( '%04d-%02d', $year, $month ) );
		return self::get_closing( $vehicle_id, $year, $month );
	}

	public static function reopen_closing( $vehicle_id, $year, $month, $reason ) {
		global $wpdb;
		$c = self::get_closing( $vehicle_id, $year, $month );
		if ( ! $c ) {
			return new WP_Error( 'jff_not_closed', 'That month is not closed.', array( 'status' => 400 ) );
		}
		$wpdb->update( $wpdb->prefix . 'jff_financial_closings', array(
			'status'          => 'open',
			'reopened_reason' => sanitize_textarea_field( $reason ),
			'reopened_by'     => self::uid(),
			'reopened_at'     => current_time( 'mysql' ),
		), array( 'id' => (int) $c->id ) );
		self::log( 'month_reopened', 'vehicle', $vehicle_id, 'Vehicle #' . $vehicle_id, $reason );
		return self::get_closing( $vehicle_id, $year, $month );
	}

	/**
	 * Sum of an owner's closed-month entitlement for a vehicle. Optional
	 * [$year]/[$month] scope it to a year or a single month (0 = all / lifetime).
	 */
	public static function closed_entitlement_total( $vehicle_id, $owner_id, $year = 0, $month = 0 ) {
		$total = 0.0;
		foreach ( self::get_closings( $vehicle_id ) as $c ) {
			if ( $c->status !== 'closed' || empty( $c->snapshot ) ) {
				continue;
			}
			if ( $year && (int) $c->period_year !== (int) $year ) {
				continue;
			}
			if ( $month && (int) $c->period_month !== (int) $month ) {
				continue;
			}
			$snap = json_decode( $c->snapshot, true );
			// Snapshot is the full monthly statement: owners live under
			// ['ownership']['owners']. (Tolerate a flat ['owners'] too.)
			$owners = $snap['ownership']['owners'] ?? ( $snap['owners'] ?? array() );
			foreach ( (array) $owners as $o ) {
				if ( (int) ( $o['owner_id'] ?? 0 ) === (int) $owner_id ) {
					$total += (float) ( $o['entitlement'] ?? 0 );
				}
			}
		}
		return round( $total, 2 );
	}

	// ======================================================================
	// §6  RECURRING TEMPLATES
	// ======================================================================

	public static function get_recurring( $vehicle_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}jff_recurring_templates WHERE vehicle_id = %d ORDER BY type ASC, id ASC",
			absint( $vehicle_id )
		) );
	}

	public static function insert_recurring( $data ) {
		global $wpdb;
		$row = array(
			'vehicle_id'      => absint( $data['vehicle_id'] ?? 0 ),
			'type'            => in_array( $data['type'] ?? '', array( 'expense', 'emi', 'rd', 'salary', 'union', 'other' ), true ) ? $data['type'] : 'expense',
			'category'        => sanitize_text_field( $data['category'] ?? '' ),
			'expected_amount' => (float) ( $data['expected_amount'] ?? 0 ),
			'due_day'         => max( 1, min( 31, absint( $data['due_day'] ?? 1 ) ) ),
			'frequency'       => in_array( $data['frequency'] ?? '', array( 'monthly', 'quarterly', 'yearly' ), true ) ? $data['frequency'] : 'monthly',
			'is_active'       => isset( $data['is_active'] ) && ! $data['is_active'] ? 0 : 1,
			'notes'           => sanitize_textarea_field( $data['notes'] ?? '' ),
			'created_by'      => self::uid(),
		);
		if ( $row['vehicle_id'] <= 0 ) {
			return new WP_Error( 'jff_invalid', 'Vehicle is required.', array( 'status' => 400 ) );
		}
		$wpdb->insert( $wpdb->prefix . 'jff_recurring_templates', $row );
		return $wpdb->insert_id;
	}

	public static function update_recurring( $id, $data ) {
		global $wpdb;
		$fields = array();
		foreach ( array( 'category', 'notes' ) as $k ) {
			if ( isset( $data[ $k ] ) ) { $fields[ $k ] = sanitize_text_field( $data[ $k ] ); }
		}
		if ( isset( $data['expected_amount'] ) ) { $fields['expected_amount'] = (float) $data['expected_amount']; }
		if ( isset( $data['due_day'] ) )         { $fields['due_day'] = max( 1, min( 31, absint( $data['due_day'] ) ) ); }
		if ( isset( $data['is_active'] ) )       { $fields['is_active'] = $data['is_active'] ? 1 : 0; }
		if ( isset( $data['last_generated_period'] ) ) { $fields['last_generated_period'] = sanitize_text_field( $data['last_generated_period'] ); }
		if ( $fields ) {
			$wpdb->update( $wpdb->prefix . 'jff_recurring_templates', $fields, array( 'id' => absint( $id ) ) );
		}
		return true;
	}

	public static function delete_recurring( $id ) {
		global $wpdb;
		return (bool) $wpdb->delete( $wpdb->prefix . 'jff_recurring_templates', array( 'id' => absint( $id ) ) );
	}

	/** Active templates not yet generated for the given period (YYYY-MM). */
	public static function pending_recurring( $vehicle_id, $period ) {
		$out = array();
		foreach ( self::get_recurring( $vehicle_id ) as $r ) {
			if ( (int) $r->is_active === 1 && $r->last_generated_period !== $period ) {
				$out[] = $r;
			}
		}
		return $out;
	}

	// ======================================================================
	// §13  LIFETIME HELPERS
	// ======================================================================

	/** Ids of every company-owned vehicle (finance profit centres). */
	public static function own_vehicle_ids() {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col(
			"SELECT id FROM {$wpdb->prefix}jtb_vehicles WHERE owner_type = 'own' ORDER BY vehicle_name ASC"
		) );
	}

	/** Outstanding loan for a vehicle as of a date (opening − principal paid to date). */
	public static function loan_outstanding_asof( $vehicle_id, $date ) {
		global $wpdb;
		$total = 0.0;
		foreach ( self::get_loans( $vehicle_id ) as $loan ) {
			$paid = (float) $wpdb->get_var( $wpdb->prepare(
				"SELECT COALESCE(SUM(principal_portion + extra_principal),0)
				 FROM {$wpdb->prefix}jff_loan_transactions
				 WHERE loan_id = %d AND is_voided = 0 AND txn_date <= %s",
				(int) $loan->id, $date
			) );
			$out = (float) $loan->opening_outstanding - $paid;
			$total += $out > 0 ? $out : 0;
		}
		return round( $total, 2 );
	}

	/** Earliest financial activity date for a vehicle (for the lifetime range). */
	public static function earliest_activity( $vehicle_id ) {
		global $wpdb;
		$vehicle_id = absint( $vehicle_id );
		$fin = self::get_vehicle_finance( $vehicle_id );
		if ( $fin && $fin->financial_opening_date ) {
			return $fin->financial_opening_date;
		}
		$dates = array();
		$dates[] = $wpdb->get_var( $wpdb->prepare(
			"SELECT MIN(DATE(start_date)) FROM {$wpdb->prefix}jtb_bookings WHERE vehicle_id = %d AND is_deleted = 0", $vehicle_id ) );
		$dates[] = $wpdb->get_var( $wpdb->prepare(
			"SELECT MIN(expense_date) FROM {$wpdb->prefix}jff_vehicle_expenses WHERE vehicle_id = %d", $vehicle_id ) );
		$dates[] = $wpdb->get_var( $wpdb->prepare(
			"SELECT MIN(loan_start_date) FROM {$wpdb->prefix}jff_vehicle_loans WHERE vehicle_id = %d", $vehicle_id ) );
		$dates = array_filter( $dates );
		return $dates ? min( $dates ) : null;
	}

	/** Total capital contributed on a vehicle (all owners). */
	public static function capital_total_vehicle( $vehicle_id ) {
		global $wpdb;
		return round( (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(amount),0) FROM {$wpdb->prefix}jff_capital_contributions WHERE vehicle_id = %d AND is_voided = 0 AND type <> 'adjustment'",
			absint( $vehicle_id )
		) ), 2 );
	}

	/** Total owner withdrawals on a vehicle (all owners). */
	public static function withdrawals_total_vehicle( $vehicle_id ) {
		global $wpdb;
		return round( (float) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(amount),0) FROM {$wpdb->prefix}jff_owner_withdrawals WHERE vehicle_id = %d AND is_voided = 0 AND type <> 'adjustment'",
			absint( $vehicle_id )
		) ), 2 );
	}

	// ======================================================================
	// SHARED: soft-void helper
	// ======================================================================

	private static function void_row( $slug, $id, $reason, $log_action, $log_type ) {
		global $wpdb;
		$ok = $wpdb->update(
			$wpdb->prefix . $slug,
			array(
				'is_voided'   => 1,
				'void_reason' => sanitize_textarea_field( $reason ),
				'voided_by'   => self::uid(),
				'voided_at'   => current_time( 'mysql' ),
			),
			array( 'id' => absint( $id ) ),
			array( '%d', '%s', '%d', '%s' ),
			array( '%d' )
		);
		self::log( $log_action, $log_type, $id, '#' . $id, $reason );
		return false !== $ok;
	}

	// ======================================================================
	// §3  ON-ROAD PRICE BREAKUP
	// ======================================================================

	/** The standard line items an on-road price is built from. */
	public static function default_cost_labels() {
		return array(
			'Vehicle Cost', 'TCS', 'Permit Fees', 'Insurance', 'Number Plate',
			'Fastag', 'Accessories', 'Tape', 'Membership', 'RTO',
			'Speed Governor', 'Diesel',
		);
	}

	public static function get_cost_items( $vehicle_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}jff_vehicle_cost_items
			 WHERE vehicle_id = %d ORDER BY sort_order ASC, id ASC",
			absint( $vehicle_id )
		) );
	}

	/**
	 * Replace a vehicle's whole breakup in one shot. The modal always posts the
	 * full list, so a replace keeps the stored rows and the screen identical
	 * and avoids per-row add/edit/delete plumbing.
	 */
	public static function replace_cost_items( $vehicle_id, $items ) {
		global $wpdb;
		$vehicle_id = absint( $vehicle_id );
		if ( $vehicle_id <= 0 ) {
			return new WP_Error( 'jff_invalid', 'A vehicle is required.', array( 'status' => 400 ) );
		}
		$t = $wpdb->prefix . 'jff_vehicle_cost_items';
		$wpdb->delete( $t, array( 'vehicle_id' => $vehicle_id ), array( '%d' ) );

		$order = 0;
		$total = 0.0;
		foreach ( (array) $items as $it ) {
			$label = sanitize_text_field( $it['label'] ?? '' );
			if ( '' === $label ) {
				continue;
			}
			$amount = round( (float) ( $it['amount'] ?? 0 ), 2 );
			$kind   = ( ( $it['kind'] ?? '' ) === 'expense' ) ? 'expense' : 'capital';
			$wpdb->insert( $t, array(
				'vehicle_id' => $vehicle_id,
				'label'      => $label,
				'amount'     => $amount,
				'kind'       => $kind,
				'sort_order' => $order++,
				'notes'      => sanitize_textarea_field( $it['notes'] ?? '' ),
				'created_by' => self::uid(),
			) );
			if ( 'capital' === $kind ) {
				$total += $amount;
			}
		}

		// Keep the headline purchase price in step with the breakup so every
		// existing report that reads purchase_price stays correct.
		// A targeted update only — upsert_vehicle_finance() rewrites every
		// column, which would wipe the rest of the setup.
		if ( $order > 0 ) {
			$ft = $wpdb->prefix . 'jff_vehicle_finance';
			if ( self::get_vehicle_finance( $vehicle_id ) ) {
				$wpdb->update( $ft, array( 'purchase_price' => round( $total, 2 ) ), array( 'vehicle_id' => $vehicle_id ) );
			} else {
				$wpdb->insert( $ft, array( 'vehicle_id' => $vehicle_id, 'purchase_price' => round( $total, 2 ) ) );
			}
		}
		self::log( 'cost_items_saved', 'vehicle', $vehicle_id, 'Vehicle #' . $vehicle_id, 'on-road ' . round( $total, 2 ) );
		return round( $total, 2 );
	}

	/** On-road price: the breakup when it exists, else the stored headline. */
	public static function on_road_total( $vehicle_id ) {
		global $wpdb;
		$sum = $wpdb->get_var( $wpdb->prepare(
			"SELECT SUM(amount) FROM {$wpdb->prefix}jff_vehicle_cost_items
			 WHERE vehicle_id = %d AND kind = 'capital'",
			absint( $vehicle_id )
		) );
		if ( null !== $sum ) {
			return round( (float) $sum, 2 );
		}
		$f = self::get_vehicle_finance( $vehicle_id );
		return $f ? round( (float) $f->purchase_price, 2 ) : 0.0;
	}

	// ======================================================================
	// §7  EMI AMORTISATION SCHEDULE
	// ======================================================================

	/** Standard reducing-balance EMI. Falls back to straight division at 0%. */
	public static function emi_for( $principal, $annual_rate, $months ) {
		$p = (float) $principal;
		$n = (int) $months;
		$r = (float) $annual_rate / 12 / 100;
		if ( $p <= 0 || $n <= 0 ) {
			return 0.0;
		}
		if ( $r <= 0 ) {
			return round( $p / $n, 2 );
		}
		$f = pow( 1 + $r, $n );
		return round( $p * $r * $f / ( $f - 1 ), 2 );
	}

	/** Months needed to clear `principal` at `emi`, when tenure was not given. */
	public static function tenure_for( $principal, $annual_rate, $emi ) {
		$p = (float) $principal;
		$e = (float) $emi;
		$r = (float) $annual_rate / 12 / 100;
		if ( $p <= 0 || $e <= 0 ) {
			return 0;
		}
		if ( $r <= 0 ) {
			return (int) ceil( $p / $e );
		}
		// An EMI at or below the first month's interest never clears the loan.
		if ( $e <= $p * $r ) {
			return 0;
		}
		return (int) ceil( -log( 1 - ( $p * $r / $e ) ) / log( 1 + $r ) );
	}

	public static function get_loan_schedule( $loan_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}jff_loan_schedule
			 WHERE loan_id = %d ORDER BY installment_no ASC",
			absint( $loan_id )
		) );
	}

	/**
	 * Build the planned instalment-by-instalment schedule from the loan terms.
	 * Actual payments are not touched — this is the plan the ledger is read
	 * against, so regenerating it is always safe.
	 */
	public static function generate_loan_schedule( $loan_id ) {
		global $wpdb;
		$loan_id = absint( $loan_id );
		$loan = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}jff_vehicle_loans WHERE id = %d", $loan_id
		) );
		if ( ! $loan ) {
			return new WP_Error( 'jff_not_found', 'Loan not found.', array( 'status' => 404 ) );
		}

		$principal = (float) $loan->original_amount;
		if ( $principal <= 0 ) {
			$principal = (float) $loan->opening_outstanding;
		}
		$rate   = (float) $loan->annual_interest_rate;
		$months = (int) $loan->tenure_months;
		$emi    = (float) $loan->emi_amount;

		if ( $months <= 0 && $emi > 0 ) {
			$months = self::tenure_for( $principal, $rate, $emi );
		}
		if ( $emi <= 0 && $months > 0 ) {
			$emi = self::emi_for( $principal, $rate, $months );
		}
		if ( $principal <= 0 || $months <= 0 || $emi <= 0 ) {
			return new WP_Error(
				'jff_invalid',
				'Set the loan amount, interest rate and either a tenure or an EMI first.',
				array( 'status' => 400 )
			);
		}
		$months = min( $months, 600 );

		$t = $wpdb->prefix . 'jff_loan_schedule';
		$wpdb->delete( $t, array( 'loan_id' => $loan_id ), array( '%d' ) );

		$start = $loan->loan_start_date ?: current_time( 'Y-m-d' );
		$day   = max( 1, min( 28, (int) $loan->emi_due_day ) );
		$base  = substr( $start, 0, 7 ) . '-01';
		$r     = $rate / 12 / 100;
		$bal   = $principal;
		$rows  = 0;

		for ( $i = 1; $i <= $months && $bal > 0.004; $i++ ) {
			$interest  = round( $bal * $r, 2 );
			$pay       = $emi;
			$principal_part = round( $pay - $interest, 2 );
			// Last instalment (or any rounding tail) settles the balance exactly.
			if ( $principal_part >= $bal || $i === $months ) {
				$principal_part = round( $bal, 2 );
				$pay            = round( $principal_part + $interest, 2 );
			}
			$closing = round( $bal - $principal_part, 2 );

			$due = gmdate( 'Y-m-d', strtotime( $base . ' +' . ( $i - 1 ) . ' month' ) );
			$due = substr( $due, 0, 8 ) . str_pad( $day, 2, '0', STR_PAD_LEFT );

			$wpdb->insert( $t, array(
				'loan_id'           => $loan_id,
				'installment_no'    => $i,
				'due_date'          => $due,
				'opening_balance'   => round( $bal, 2 ),
				'emi_amount'        => $pay,
				'interest_portion'  => $interest,
				'principal_portion' => $principal_part,
				'closing_balance'   => $closing,
				'status'            => 'due',
			) );
			$bal = $closing;
			$rows++;
		}

		// Mark the earliest instalments paid, one per recorded payment, so the
		// plan lines up with the ledger without guessing dates.
		$paid = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}jff_loan_transactions
			 WHERE loan_id = %d AND type = 'emi' AND is_voided = 0", $loan_id
		) );
		if ( $paid > 0 ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE {$t} SET status = 'paid' WHERE loan_id = %d ORDER BY installment_no ASC LIMIT %d",
				$loan_id, $paid
			) );
		}
		self::log( 'loan_schedule_built', 'loan', $loan_id, 'Loan #' . $loan_id, $rows . ' instalments' );
		return $rows;
	}


	/** Company-owned vehicles, the only ones finance tracks. */
	public static function finance_vehicles() {
		$out = array();
		if ( ! class_exists( 'WPYOGFLEET_DB' ) ) {
			return $out;
		}
		foreach ( WPYOGFLEET_DB::get_vehicles() as $v ) {
			if ( isset( $v->owner_type ) && 'own' === $v->owner_type ) {
				$out[] = array(
					'id'   => (int) $v->id,
					'name' => $v->vehicle_name . ( $v->registration_number ? ' · ' . $v->registration_number : '' ),
				);
			}
		}
		return $out;
	}

	/** How many EMIs have actually been recorded against a loan. */
	public static function emi_paid_count( $loan_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}jff_loan_transactions
			 WHERE loan_id = %d AND type = 'emi' AND is_voided = 0",
			absint( $loan_id )
		) );
	}


	/**
	 * Replay every payment from the loan's starting balance, rewriting each
	 * row's interest/principal split and closing balance. Needed whenever the
	 * terms change or a payment is voided, since each row's split depends on
	 * the balance left by the one before it.
	 */
	public static function recalc_loan_ledger( $loan_id ) {
		global $wpdb;
		$loan_id = absint( $loan_id );
		$loan    = self::get_loan( $loan_id );
		if ( ! $loan ) {
			return new WP_Error( 'jff_not_found', 'Loan not found.', array( 'status' => 404 ) );
		}
		$t    = $wpdb->prefix . 'jff_loan_transactions';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$t} WHERE loan_id = %d AND is_voided = 0 ORDER BY txn_date ASC, id ASC",
			$loan_id
		) );

		$bal = self::loan_starting_balance( $loan );
		$n   = 0;
		foreach ( $rows as $r ) {
			$extra = (float) $r->extra_principal;
			if ( 'opening' === $r->type ) {
				$interest = $principal = 0.0;
				$bal = round( (float) $r->closing_balance, 2 );
			} elseif ( 'emi' === $r->type ) {
				list( $interest, $principal, $bal ) = self::split_emi( $loan, $bal, (float) $r->emi_amount, $extra );
			} elseif ( 'extra_principal' === $r->type ) {
				$interest = $principal = 0.0;
				$bal = max( 0.0, round( $bal - $extra, 2 ) );
			} else { // charge / adjustment keep their stated split
				$interest  = (float) $r->interest_portion;
				$principal = (float) $r->principal_portion;
				$bal = max( 0.0, round( $bal - $principal - $extra, 2 ) );
			}
			$wpdb->update( $t, array(
				'interest_portion'  => $interest,
				'principal_portion' => $principal,
				'closing_balance'   => $bal,
			), array( 'id' => $r->id ) );
			$n++;
		}

		// The status follows the balance, so a loan wrongly closed comes back.
		$wpdb->update(
			$wpdb->prefix . 'jff_vehicle_loans',
			array( 'status' => ( $n > 0 && $bal <= 0.004 ) ? 'closed' : 'active' ),
			array( 'id' => $loan_id )
		);
		self::log( 'loan_ledger_recalculated', 'loan', $loan_id, $loan->lender, $n . ' payments' );
		return array( 'transactions' => $n, 'outstanding' => round( $bal, 2 ) );
	}

}
