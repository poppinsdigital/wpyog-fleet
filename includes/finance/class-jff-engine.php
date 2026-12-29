<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calculation engine for Jagat Fleet Finance.
 *
 * Phase 1: Monthly statement — Revenue & Profit (accrual) and the cash-flow
 * basics. Phase 2 adds the full cash-flow → reserve/RD → distributable →
 * owner-entitlement chain (§10), month-end closing snapshots (§15) and the
 * consolidated owner dashboard (§14).
 */
class JFF_Engine {

	// =====================================================================
	// MONTHLY STATEMENT (§12 A/B/D)
	// =====================================================================

	public static function monthly_statement( $vehicle_id, $year, $month ) {
		$vehicle_id = absint( $vehicle_id );
		$year       = (int) $year;
		$month       = (int) $month;

		$rev  = JFF_DB::vehicle_revenue( $vehicle_id, $year, $month );
		$vexp = JFF_DB::vehicle_expenses_total( $vehicle_id, $year, $month );          // all (P&L)
		$vexp_cash = JFF_DB::vehicle_expenses_total( $vehicle_id, $year, $month, true ); // cash only
		$loan = JFF_DB::loan_month_totals( $vehicle_id, $year, $month );

		$revenue       = $rev['revenue'];
		$trip_expenses = $rev['trip_expenses'];
		$op_before_fin = round( $revenue - $trip_expenses - $vexp, 2 );
		$interest      = $loan['interest'];
		$profit_after  = round( $op_before_fin - $interest, 2 );

		// Cash flow — reserve/owner-funded expenses excluded (funded elsewhere).
		$cash_in        = $rev['cash_collected'];
		$cash_operating = round( $trip_expenses + $vexp_cash, 2 );
		$cash_emi       = $loan['cash_out'];
		$net_cash       = round( $cash_in - $cash_operating - $cash_emi, 2 );

		// Reserves / RD and distribution (§10)
		$reserves = JFF_DB::reserve_month_totals( $vehicle_id, $year, $month );
		$rd       = JFF_DB::rd_month_contrib( $vehicle_id, $year, $month );
		$distributable = round(
			$net_cash - $rd - $reserves['allocated'] + $reserves['released'], 2
		);

		$dist = self::distribute( $vehicle_id, $year, $month, max( 0, $distributable ) );

		return array(
			'vehicle_id' => $vehicle_id,
			'year'       => $year,
			'month'      => $month,
			'closed'     => JFF_DB::is_period_closed( $vehicle_id, $year, $month ),
			'revenue_profit' => array(
				'trips'                       => $rev['trips'],
				'revenue'                     => $revenue,
				'gst'                         => $rev['gst'],
				'direct_trip_expenses'        => $trip_expenses,
				'monthly_operating_expenses'  => $vexp,
				'operating_profit_before_fin' => $op_before_fin,
				'loan_interest'               => $interest,
				'profit_after_financing'      => $profit_after,
			),
			'cash_flow' => array(
				'cash_collected'      => $cash_in,
				'operating_paid'      => $cash_operating,
				'emi_and_loan_paid'   => $cash_emi,
				'loan_principal_paid' => $loan['principal'],
				'net_cash_generated'  => $net_cash,
				'rd_contribution'     => $rd,
				'reserve_allocated'   => $reserves['allocated'],
				'reserve_released'    => $reserves['released'],
				'distributable'       => $distributable,
			),
			'ownership' => $dist,
		);
	}

	/**
	 * Split a distributable amount across the equity holders effective at the
	 * month end, using integer-paise largest-remainder so shares sum exactly.
	 */
	public static function distribute( $vehicle_id, $year, $month, $distributable ) {
		list( , $end ) = JFF_DB::month_bounds( $year, $month );
		$equity = JFF_DB::get_equity( $vehicle_id, $end );
		$shares = self::split_by_percent( $distributable, $equity );

		$owners = array();
		foreach ( $equity as $e ) {
			$owner_id = (int) $e->owner_id;
			$owners[] = array(
				'owner_id'    => $owner_id,
				'owner_name'  => $e->owner_name,
				'percent'     => (float) $e->percent,
				'entitlement' => $shares[ $owner_id ] ?? 0.0,
			);
		}
		return array(
			'distributable' => round( (float) $distributable, 2 ),
			'owners'        => $owners,
		);
	}

	/**
	 * Largest-remainder split in paise. [$equity] is a list of rows with
	 * owner_id + percent. Returns owner_id => amount summing exactly to $total.
	 */
	public static function split_by_percent( $total, $equity ) {
		$out = array();
		$cents = (int) round( (float) $total * 100 );
		if ( $cents <= 0 || empty( $equity ) ) {
			foreach ( $equity as $e ) {
				$out[ (int) $e->owner_id ] = 0.0;
			}
			return $out;
		}
		$floors = array();
		$remainders = array();
		$assigned = 0;
		foreach ( $equity as $e ) {
			$raw = $cents * (float) $e->percent / 100.0;
			$f   = (int) floor( $raw );
			$floors[ (int) $e->owner_id ] = $f;
			$remainders[ (int) $e->owner_id ] = $raw - $f;
			$assigned += $f;
		}
		$leftover = $cents - $assigned;
		// Hand the leftover paise to the largest remainders first.
		arsort( $remainders );
		foreach ( array_keys( $remainders ) as $owner_id ) {
			if ( $leftover <= 0 ) {
				break;
			}
			$floors[ $owner_id ]++;
			$leftover--;
		}
		foreach ( $floors as $owner_id => $paise ) {
			$out[ $owner_id ] = round( $paise / 100, 2 );
		}
		return $out;
	}

	/**
	 * Largest-remainder split of [$total] across [$weights] (id => weight), in
	 * paise so the parts sum exactly. Used to attribute shared-RD interest to
	 * vehicles by their contributed balance.
	 */
	public static function split_by_weight( $total, $weights ) {
		$out = array();
		$sum = array_sum( $weights );
		$cents = (int) round( (float) $total * 100 );
		if ( $cents === 0 || $sum <= 0 ) {
			foreach ( $weights as $id => $w ) { $out[ $id ] = 0.0; }
			return $out;
		}
		$floors = array();
		$remainders = array();
		$assigned = 0;
		foreach ( $weights as $id => $w ) {
			$raw = $cents * $w / $sum;
			$f = (int) floor( $raw );
			$floors[ $id ] = $f;
			$remainders[ $id ] = $raw - $f;
			$assigned += $f;
		}
		$leftover = $cents - $assigned;
		arsort( $remainders );
		foreach ( array_keys( $remainders ) as $id ) {
			if ( $leftover <= 0 ) { break; }
			$floors[ $id ]++; $leftover--;
		}
		foreach ( $floors as $id => $paise ) { $out[ $id ] = round( $paise / 100, 2 ); }
		return $out;
	}

	// =====================================================================
	// OWNER ENTITLEMENT / WITHDRAWALS (§11)
	// =====================================================================

	/**
	 * Per-owner closed entitlement, withdrawals and unwithdrawn balance for a
	 * vehicle. Only closed months contribute entitlement; the open month is
	 * provisional and shown separately on the statement.
	 */
	public static function owner_balances( $vehicle_id ) {
		$vehicle_id = absint( $vehicle_id );
		$equity = JFF_DB::get_equity( $vehicle_id );
		$rows = array();
		foreach ( $equity as $e ) {
			$owner_id   = (int) $e->owner_id;
			$entitled   = JFF_DB::closed_entitlement_total( $vehicle_id, $owner_id );
			$withdrawn  = JFF_DB::withdrawals_total( $vehicle_id, $owner_id );
			$rows[] = array(
				'owner_id'    => $owner_id,
				'owner_name'  => $e->owner_name,
				'percent'     => (float) $e->percent,
				'entitled'    => $entitled,
				'withdrawn'   => $withdrawn,
				'unwithdrawn' => round( $entitled - $withdrawn, 2 ),
				'capital'     => JFF_DB::capital_total( $vehicle_id, $owner_id ),
			);
		}
		return $rows;
	}

	// =====================================================================
	// MONTH-END CLOSING (§15)
	// =====================================================================

	public static function close_month( $vehicle_id, $year, $month ) {
		$vehicle_id = absint( $vehicle_id );
		$year = (int) $year; $month = (int) $month;

		$now = (int) ( gmdate( 'Y' ) * 12 + gmdate( 'n' ) );
		if ( $year * 12 + $month > $now ) {
			return new WP_Error( 'jff_future', 'A future month cannot be closed.', array( 'status' => 400 ) );
		}
		$stmt = self::monthly_statement( $vehicle_id, $year, $month );
		$rp = $stmt['revenue_profit'];
		$cf = $stmt['cash_flow'];

		$fields = array(
			'revenue'            => $rp['revenue'],
			'cash_collected'     => $cf['cash_collected'],
			'operating_expenses' => $rp['monthly_operating_expenses'] + $rp['direct_trip_expenses'],
			'interest_paid'      => $rp['loan_interest'],
			'principal_paid'     => $cf['loan_principal_paid'],
			'reserve_allocated'  => $cf['reserve_allocated'],
			'rd_contributed'     => $cf['rd_contribution'],
			'distributable'      => $cf['distributable'],
		);
		return JFF_DB::save_closing( $vehicle_id, $year, $month, $fields, $stmt );
	}

	// =====================================================================
	// VEHICLE SUMMARY (extended with reserves + RD)
	// =====================================================================

	public static function vehicle_summary( $vehicle_id ) {
		$vehicle_id = absint( $vehicle_id );
		$finance = JFF_DB::get_vehicle_finance( $vehicle_id );
		$loans   = JFF_DB::get_loans( $vehicle_id );

		$outstanding = 0.0;
		foreach ( $loans as $loan ) {
			$outstanding += JFF_DB::loan_outstanding( $loan->id );
		}
		$reserve = JFF_DB::reserve_total_balance( $vehicle_id );
		$rd      = JFF_DB::rd_vehicle_total( $vehicle_id );
		$equity  = JFF_DB::get_equity( $vehicle_id );
		$est     = $finance ? (float) $finance->estimated_value : 0.0;

		return array(
			'vehicle_id'       => $vehicle_id,
			'finance'          => $finance,
			'loans'            => $loans,
			'outstanding_loan' => round( $outstanding, 2 ),
			'reserve_balance'  => $reserve,
			'rd_balance'       => $rd,
			'equity'           => $equity,
			'owner_balances'   => self::owner_balances( $vehicle_id ),
			'estimated_value'  => $est,
			'estimated_equity' => round( $est + $reserve + $rd - $outstanding, 2 ),
		);
	}

	// =====================================================================
	// LIFETIME DASHBOARD (§13)
	// =====================================================================

	public static function lifetime( $vehicle_id ) {
		$vehicle_id = absint( $vehicle_id );
		$start = JFF_DB::earliest_activity( $vehicle_id );
		if ( ! $start ) {
			$start = current_time( 'Y-m-01' );
		}
		$sy = (int) substr( $start, 0, 4 );
		$sm = (int) substr( $start, 5, 2 );
		$idx    = $sy * 12 + ( $sm - 1 );
		$endIdx = (int) gmdate( 'Y' ) * 12 + ( (int) gmdate( 'n' ) - 1 );

		$months = array();
		$cum = array( 'revenue' => 0.0, 'expenses' => 0.0, 'interest' => 0.0,
			'profit' => 0.0, 'net_cash' => 0.0, 'principal' => 0.0 );
		$guard = 0;
		while ( $idx <= $endIdx && $guard < 120 ) {
			$y = intdiv( $idx, 12 );
			$m = ( $idx % 12 ) + 1;
			$st = self::monthly_statement( $vehicle_id, $y, $m );
			$rp = $st['revenue_profit'];
			$cf = $st['cash_flow'];
			list( , $end ) = JFF_DB::month_bounds( $y, $m );
			$expenses = round( $rp['direct_trip_expenses'] + $rp['monthly_operating_expenses'], 2 );
			$months[] = array(
				'year'         => $y,
				'month'        => $m,
				'revenue'      => $rp['revenue'],
				'expenses'     => $expenses,
				'profit'       => $rp['profit_after_financing'],
				'net_cash'     => $cf['net_cash_generated'],
				'closing_loan' => JFF_DB::loan_outstanding_asof( $vehicle_id, $end ),
			);
			$cum['revenue']   += $rp['revenue'];
			$cum['expenses']  += $expenses;
			$cum['interest']  += $rp['loan_interest'];
			$cum['profit']    += $rp['profit_after_financing'];
			$cum['net_cash']  += $cf['net_cash_generated'];
			$cum['principal'] += $cf['loan_principal_paid'];
			$idx++; $guard++;
		}

		$summary = self::vehicle_summary( $vehicle_id );
		$finance = $summary['finance'];
		$financed = 0.0;
		foreach ( $summary['loans'] as $loan ) { $financed += (float) $loan->original_amount; }
		$unwithdrawn = 0.0;
		foreach ( $summary['owner_balances'] as $b ) { $unwithdrawn += (float) $b['unwithdrawn']; }

		$investment = $finance ? (float) $finance->initial_investment : 0.0;
		if ( $investment <= 0 ) { $investment = JFF_DB::on_road_total( $vehicle_id ); }
		$roi = $investment > 0 ? round( $cum['profit'] / $investment * 100, 2 ) : null;

		return array(
			'vehicle_id' => $vehicle_id,
			'metrics' => array(
				'original_investment'   => $investment,
				'owner_capital'         => JFF_DB::capital_total_vehicle( $vehicle_id ),
				'total_loan_financed'   => round( $financed, 2 ),
				'cumulative_revenue'    => round( $cum['revenue'], 2 ),
				'total_operating_expenses' => round( $cum['expenses'], 2 ),
				'total_interest'        => round( $cum['interest'], 2 ),
				'cumulative_profit'     => round( $cum['profit'], 2 ),
				'cumulative_net_cash'   => round( $cum['net_cash'], 2 ),
				'total_principal_repaid'=> round( $cum['principal'], 2 ),
				'current_outstanding_loan' => $summary['outstanding_loan'],
				'reserve_balance'       => $summary['reserve_balance'],
				'rd_balance'            => $summary['rd_balance'],
				'total_withdrawals'     => JFF_DB::withdrawals_total_vehicle( $vehicle_id ),
				'unwithdrawn'           => round( $unwithdrawn, 2 ),
				'estimated_value'       => $summary['estimated_value'],
				'estimated_equity'      => $summary['estimated_equity'],
				'roi_percent'           => $roi,
			),
			'months' => $months,
		);
	}

	// =====================================================================
	// FLEET FINANCIAL SUMMARY (§18-3)
	// =====================================================================

	public static function fleet_summary( $year, $month ) {
		$rows = array();
		$tot = array( 'revenue' => 0.0, 'profit' => 0.0, 'net_cash' => 0.0, 'distributable' => 0.0 );
		foreach ( JFF_DB::own_vehicle_ids() as $vid ) {
			$st = self::monthly_statement( $vid, $year, $month );
			$rp = $st['revenue_profit']; $cf = $st['cash_flow'];
			$rows[] = array(
				'vehicle_id'    => $vid,
				'vehicle_name'  => self::vehicle_name( $vid ),
				'revenue'       => $rp['revenue'],
				'profit'        => $rp['profit_after_financing'],
				'net_cash'      => $cf['net_cash_generated'],
				'distributable' => $cf['distributable'],
			);
			$tot['revenue']       += $rp['revenue'];
			$tot['profit']        += $rp['profit_after_financing'];
			$tot['net_cash']      += $cf['net_cash_generated'];
			$tot['distributable'] += $cf['distributable'];
		}
		foreach ( $tot as $k => $v ) { $tot[ $k ] = round( $v, 2 ); }
		return array( 'year' => (int) $year, 'month' => (int) $month, 'vehicles' => $rows, 'totals' => $tot );
	}

	// =====================================================================
	// CSV EXPORT (§18)
	// =====================================================================

	public static function export_csv( $report, $args ) {
		$vehicle_id = absint( $args['vehicle_id'] ?? 0 );
		switch ( $report ) {
			case 'vehicle-expenses':
				$header = array( 'Date', 'Category', 'Amount', 'Paid To', 'Mode', 'Source', 'Notes' );
				$rows = array();
				foreach ( JFF_DB::get_vehicle_expenses( array( 'vehicle_id' => $vehicle_id ) ) as $e ) {
					$rows[] = array( $e->expense_date, $e->category, $e->amount, $e->paid_to, $e->payment_mode, $e->source_of_funds, $e->notes );
				}
				break;
			case 'loan-ledger':
				$header = array( 'Date', 'Type', 'EMI', 'Interest', 'Principal', 'Extra', 'Charges', 'Closing Balance' );
				$rows = array();
				foreach ( JFF_DB::get_loan_transactions( array( 'vehicle_id' => $vehicle_id ) ) as $t ) {
					$rows[] = array( $t->txn_date, $t->type, $t->emi_amount, $t->interest_portion, $t->principal_portion, $t->extra_principal, $t->charges, $t->closing_balance );
				}
				break;
			case 'reserve-statement':
				$header = array( 'Date', 'Type', 'Amount', 'Notes' );
				$rows = array();
				foreach ( JFF_DB::get_reserve_movements( array( 'vehicle_id' => $vehicle_id ) ) as $r ) {
					$rows[] = array( $r->txn_date, $r->type, $r->amount, $r->notes );
				}
				break;
			case 'rd-statement':
				$header = array( 'Date', 'Type', 'Amount', 'Notes' );
				$rows = array();
				foreach ( JFF_DB::get_rd_transactions( array( 'vehicle_id' => $vehicle_id ) ) as $r ) {
					$rows[] = array( $r->txn_date, $r->type, $r->amount, $r->notes );
				}
				break;
			case 'withdrawals':
				$header = array( 'Date', 'Owner', 'Amount', 'Type' );
				$rows = array();
				foreach ( JFF_DB::get_withdrawals( array( 'vehicle_id' => $vehicle_id ) ) as $w ) {
					$rows[] = array( $w->txn_date, $w->owner_name, $w->amount, $w->type );
				}
				break;
			case 'lifetime':
				$header = array( 'Month', 'Revenue', 'Expenses', 'Profit', 'Net Cash', 'Closing Loan' );
				$rows = array();
				foreach ( self::lifetime( $vehicle_id )['months'] as $mo ) {
					$rows[] = array( sprintf( '%04d-%02d', $mo['year'], $mo['month'] ), $mo['revenue'], $mo['expenses'], $mo['profit'], $mo['net_cash'], $mo['closing_loan'] );
				}
				break;
			default:
				return new WP_Error( 'jff_bad_report', 'Unknown report type.', array( 'status' => 400 ) );
		}
		return self::to_csv( $header, $rows );
	}

	private static function to_csv( $header, $rows ) {
		$lines = array( self::csv_line( $header ) );
		foreach ( $rows as $r ) { $lines[] = self::csv_line( $r ); }
		return implode( "\r\n", $lines ) . "\r\n";
	}

	private static function csv_line( $fields ) {
		$out = array();
		foreach ( $fields as $f ) {
			$f = (string) $f;
			if ( preg_match( '/[",\r\n]/', $f ) ) {
				$f = '"' . str_replace( '"', '""', $f ) . '"';
			}
			$out[] = $f;
		}
		return implode( ',', $out );
	}

	// =====================================================================
	// CONSOLIDATED OWNER DASHBOARD (§14)
	// =====================================================================

	/**
	 * §14 Consolidated owner dashboard with filters.
	 * [$args]: vehicle_id (0 = all owned), year (0 = lifetime), month
	 * (0 = whole year). Entitlement / withdrawn / weighted profit are scoped to
	 * the period; unwithdrawn, capital and reserve/RD shares are running balances.
	 */
	public static function owner_dashboard( $owner_id, $args = array() ) {
		$owner_id   = absint( $owner_id );
		$owner      = JFF_DB::get_owner( $owner_id );
		$filter_veh = absint( $args['vehicle_id'] ?? 0 );
		$year       = absint( $args['year'] ?? 0 );
		$month      = absint( $args['month'] ?? 0 );

		// Withdrawal date range for the period.
		$from = null; $to = null;
		if ( $year && $month ) {
			list( $from, $to ) = JFF_DB::month_bounds( $year, $month );
		} elseif ( $year ) {
			$from = sprintf( '%04d-01-01', $year );
			$to   = sprintf( '%04d-12-31', $year );
		}

		$vehicle_ids = array_map( 'intval', JFF_DB::owner_vehicles( $owner_id ) );
		if ( $filter_veh ) {
			$vehicle_ids = in_array( $filter_veh, $vehicle_ids, true ) ? array( $filter_veh ) : array();
		}

		$rows = array();
		$tot = array(
			'entitled' => 0.0, 'withdrawn' => 0.0, 'unwithdrawn' => 0.0,
			'capital' => 0.0, 'reserve' => 0.0, 'rd' => 0.0,
			'weighted_profit' => 0.0, 'weighted_revenue' => 0.0, 'equity_value' => 0.0,
		);
		$asof = current_time( 'Y-m-d' );
		// The reference date the selected period ends on. The share effective
		// then is the one the period's figures belong to; before this, the
		// dashboard always read today's split, so a past month was weighted
		// with a split that did not exist yet.
		if ( $year && $month ) {
			list( , $period_end ) = JFF_DB::month_bounds( $year, $month );
		} elseif ( $year ) {
			$period_end = sprintf( '%04d-12-31', $year );
		} else {
			$period_end = $asof;
		}

		foreach ( $vehicle_ids as $vid ) {
			// One read; every share lookup below resolves against it in PHP.
			$history     = JFF_DB::get_equity_history( $vid );
			$percent     = self::percent_on( $history, $owner_id, $period_end );
			$percent_now = self::percent_on( $history, $owner_id, $asof );
			$entitled_period  = JFF_DB::closed_entitlement_total( $vid, $owner_id, $year, $month );
			$withdrawn_period = JFF_DB::withdrawals_in_range( $vid, $owner_id, $from, $to );
			$entitled_life    = JFF_DB::closed_entitlement_total( $vid, $owner_id );
			$withdrawn_life   = JFF_DB::withdrawals_total( $vid, $owner_id );
			$unwithdrawn      = round( $entitled_life - $withdrawn_life, 2 );
			$capital          = JFF_DB::capital_total( $vid, $owner_id );

			$reserve_bal = JFF_DB::reserve_total_balance( $vid );
			$rd_bal      = JFF_DB::rd_vehicle_total( $vid );
			$outstanding = JFF_DB::loan_outstanding_asof( $vid, $asof );
			$fin         = JFF_DB::get_vehicle_finance( $vid );
			$est_val     = $fin ? (float) $fin->estimated_value : 0.0;
			$veh_equity  = $est_val + $reserve_bal + $rd_bal - $outstanding;

			$pt          = self::period_totals( $vid, $owner_id, $year, $month, $history );
			$rev_period  = $pt['revenue'];
			$prof_period = $pt['profit'];

			// Reserve, RD and equity are balances as they stand today, so they
			// take today's share. Profit and revenue belong to the period, and
			// are weighted month by month with the share effective in each.
			$reserve_sh  = round( $reserve_bal * $percent_now / 100, 2 );
			$rd_sh       = round( $rd_bal * $percent_now / 100, 2 );
			$eqval       = round( $veh_equity * $percent_now / 100, 2 );
			$wp          = round( $pt['w_profit'], 2 );
			$wrev        = round( $pt['w_revenue'], 2 );

			$rows[] = array(
				'vehicle_id'       => $vid,
				'vehicle_name'     => self::vehicle_name( $vid ),
				'percent'          => $percent,
				'entitled'         => $entitled_period,
				'withdrawn'        => $withdrawn_period,
				'unwithdrawn'      => $unwithdrawn,
				'capital'          => $capital,
				'reserve_share'    => $reserve_sh,
				'rd_share'         => $rd_sh,
				'weighted_profit'  => $wp,
				'weighted_revenue' => $wrev,
				'revenue'          => round( $rev_period, 2 ),
				'profit'           => round( $prof_period, 2 ),
				'outstanding_loan' => $outstanding,
				'equity_value'     => $eqval,
			);
			$tot['entitled']         += $entitled_period;
			$tot['withdrawn']        += $withdrawn_period;
			$tot['unwithdrawn']      += $unwithdrawn;
			$tot['capital']          += $capital;
			$tot['reserve']          += $reserve_sh;
			$tot['rd']               += $rd_sh;
			$tot['weighted_profit']  += $wp;
			$tot['weighted_revenue'] += $wrev;
			$tot['equity_value']     += $eqval;
		}
		foreach ( $tot as $k => $v ) { $tot[ $k ] = round( $v, 2 ); }

		return array(
			'owner'         => $owner,
			'vehicle_count' => count( $rows ),
			'period'        => array( 'year' => $year, 'month' => $month, 'vehicle_id' => $filter_veh ),
			'vehicles'      => $rows,
			'totals'        => $tot,
		);
	}

	/**
	 * The share an owner held in a vehicle on a given date, resolved from a
	 * pre-read equity history so a month-by-month walk costs no extra queries.
	 */
	private static function percent_on( $history, $owner_id, $date ) {
		$pct = 0.0;
		foreach ( (array) $history as $e ) {
			if ( (int) $e->owner_id !== (int) $owner_id ) {
				continue;
			}
			if ( $e->effective_from > $date ) {
				continue;
			}
			if ( ! empty( $e->effective_to ) && $e->effective_to < $date ) {
				continue;
			}
			$pct += (float) $e->percent;
		}
		return $pct;
	}

	/**
	 * A vehicle's revenue and profit for the period, raw and weighted by the
	 * owner's share. The share effective in each month is applied to that
	 * month, because a single percentage cannot describe a period the split
	 * changed during. Raw and weighted come out of one walk over the months,
	 * so a yearly view builds twelve statements, not the forty-eight that
	 * separate raw and weighted passes would cost.
	 */
	private static function period_totals( $vehicle_id, $owner_id, $year, $month, $history ) {
		$rev = 0.0; $prof = 0.0; $wrev = 0.0; $wprof = 0.0;

		if ( $year && $month ) {
			$st = self::monthly_statement( $vehicle_id, $year, $month );
			list( , $end ) = JFF_DB::month_bounds( $year, $month );
			$pct   = self::percent_on( $history, $owner_id, $end ) / 100;
			$rev   = (float) $st['revenue_profit']['revenue'];
			$prof  = (float) $st['revenue_profit']['profit_after_financing'];
			$wrev  = $rev * $pct;
			$wprof = $prof * $pct;
		} elseif ( $year ) {
			for ( $m = 1; $m <= 12; $m++ ) {
				$st = self::monthly_statement( $vehicle_id, $year, $m );
				list( , $end ) = JFF_DB::month_bounds( $year, $m );
				$pct = self::percent_on( $history, $owner_id, $end ) / 100;
				$r   = (float) $st['revenue_profit']['revenue'];
				$p   = (float) $st['revenue_profit']['profit_after_financing'];
				$rev += $r; $prof += $p; $wrev += $r * $pct; $wprof += $p * $pct;
			}
		} else {
			$life = self::lifetime( $vehicle_id );
			foreach ( (array) $life['months'] as $e ) {
				list( , $end ) = JFF_DB::month_bounds( $e['year'], $e['month'] );
				$pct = self::percent_on( $history, $owner_id, $end ) / 100;
				$r   = (float) $e['revenue'];
				$p   = (float) $e['profit'];
				$rev += $r; $prof += $p; $wrev += $r * $pct; $wprof += $p * $pct;
			}
		}

		return array( 'revenue' => $rev, 'profit' => $prof, 'w_revenue' => $wrev, 'w_profit' => $wprof );
	}

	/**
	 * Name plus registration number, in the same " name · number " form the
	 * vehicle picker and the investment matrix use. A fleet with several cars
	 * of the same model reads as a list of identical "Dzire" rows without it.
	 */
	private static function vehicle_name( $vehicle_id ) {
		global $wpdb;
		$v = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT vehicle_name, registration_number FROM {$wpdb->prefix}jtb_vehicles WHERE id = %d",
			absint( $vehicle_id )
		) );
		if ( ! $v ) {
			return '';
		}
		return (string) $v->vehicle_name . ( $v->registration_number ? ' · ' . $v->registration_number : '' );
	}

	// ======================================================================
	// §3  PURCHASE FUNDING — how the on-road price was paid for
	// ======================================================================

	/**
	 * Reconciles the on-road price against the money that paid for it:
	 * loans financed plus owner capital. The gap is what is still unexplained,
	 * which is what makes a half-entered vehicle obvious on screen.
	 */
	public static function funding( $vehicle_id ) {
		$vehicle_id = absint( $vehicle_id );
		$on_road    = JFF_DB::on_road_total( $vehicle_id );
		$items      = JFF_DB::get_cost_items( $vehicle_id );

		$loans    = JFF_DB::get_loans( $vehicle_id );
		$financed = 0.0;
		$loan_rows = array();
		foreach ( $loans as $l ) {
			$amount    = (float) $l->original_amount ?: (float) $l->opening_outstanding;
			$financed += $amount;
			$months    = (int) $l->tenure_months;
			$emi       = (float) $l->emi_amount;
			if ( $months <= 0 && $emi > 0 ) {
				$months = JFF_DB::tenure_for( $amount, (float) $l->annual_interest_rate, $emi );
			}
			if ( $emi <= 0 && $months > 0 ) {
				$emi = JFF_DB::emi_for( $amount, (float) $l->annual_interest_rate, $months );
			}
			$paid = (int) JFF_DB::emi_paid_count( $l->id );
			$loan_rows[] = array(
				'loan_id'        => (int) $l->id,
				'lender'         => $l->lender,
				'amount'         => round( $amount, 2 ),
				'rate'           => (float) $l->annual_interest_rate,
				'tenure_months'  => $months,
				'emi'            => round( $emi, 2 ),
				'emi_due_day'    => (int) $l->emi_due_day,
				'start_date'     => $l->loan_start_date,
				'outstanding'    => JFF_DB::loan_outstanding( $l->id ),
				'emis_paid'      => $paid,
				'emis_remaining' => max( 0, $months - $paid ),
				'total_payable'  => round( $emi * $months, 2 ),
				'total_interest' => round( ( $emi * $months ) - $amount, 2 ),
				'status'         => $l->status,
			);
		}

		$capital = JFF_DB::capital_total_vehicle( $vehicle_id );

		return array(
			'vehicle_id'    => $vehicle_id,
			'on_road_price' => $on_road,
			'cost_items'    => $items,
			'has_breakup'   => ! empty( $items ),
			'loan_financed' => round( $financed, 2 ),
			'owner_capital' => round( $capital, 2 ),
			'down_payment'  => round( max( 0, $on_road - $financed ), 2 ),
			'funded_total'  => round( $financed + $capital, 2 ),
			'gap'           => round( $on_road - $financed - $capital, 2 ),
			'loans'         => $loan_rows,
		);
	}

	// ======================================================================
	// §14  OWNER x VEHICLE INVESTMENT MATRIX
	// ======================================================================

	/**
	 * One grid for the whole fleet: every owner against every vehicle, with
	 * what they put in and the share it bought them. An owner who put nothing
	 * into a vehicle still gets a cell, so "who funded what" reads at a glance.
	 */
	public static function investment_matrix() {
		$owners   = JFF_DB::get_owners( array( 'status' => 'active' ) );
		$vehicles = JFF_DB::finance_vehicles();

		$rows = array();
		$col_capital = array();
		$grand = 0.0;

		foreach ( $owners as $o ) {
			$cells = array();
			$owner_total = 0.0;
			foreach ( $vehicles as $v ) {
				$vid     = (int) $v['id'];
				$capital = JFF_DB::capital_total( $vid, (int) $o->id );
				$percent = 0.0;
				foreach ( JFF_DB::get_equity( $vid ) as $e ) {
					if ( (int) $e->owner_id === (int) $o->id ) {
						$percent = (float) $e->percent;
					}
				}
				$cells[] = array(
					'vehicle_id'   => $vid,
					'vehicle_name' => $v['name'],
					'capital'      => $capital,
					'percent'      => $percent,
				);
				$owner_total += $capital;
				$col_capital[ $vid ] = ( $col_capital[ $vid ] ?? 0 ) + $capital;
			}
			$grand += $owner_total;
			$rows[] = array(
				'owner_id' => (int) $o->id,
				'name'     => $o->name,
				'cells'    => $cells,
				'total'    => round( $owner_total, 2 ),
			);
		}

		$cols = array();
		foreach ( $vehicles as $v ) {
			$vid = (int) $v['id'];
			$cols[] = array(
				'vehicle_id'   => $vid,
				'vehicle_name' => $v['name'],
				'on_road'      => JFF_DB::on_road_total( $vid ),
				'capital'      => round( $col_capital[ $vid ] ?? 0, 2 ),
			);
		}

		return array(
			'owners'   => $rows,
			'vehicles' => $cols,
			'total'    => round( $grand, 2 ),
		);
	}

}
