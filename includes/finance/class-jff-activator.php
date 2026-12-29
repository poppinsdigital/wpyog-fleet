<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schema + capability setup for Jagat Fleet Finance.
 *
 * The FULL financial schema (every phase) is created up front — the accounting
 * design is settled before Phase 1, as the spec requires, so later phases add
 * only logic and endpoints, never a reworked data model.
 *
 * All tables use CREATE TABLE IF NOT EXISTS via dbDelta and are therefore
 * idempotent and repeatable; no existing table is ever touched.
 */
class JFF_Activator {

	public static function activate() {
		self::create_tables();
		self::add_capabilities();
		self::seed_expense_categories();
		update_option( 'wpyogfleet_finance_db_version', WPYOGFLEET_VERSION );
	}

	/** Run table creation again when the stored DB version is behind the code. */
	public static function maybe_upgrade() {
		if ( get_option( 'wpyogfleet_finance_db_version' ) === WPYOGFLEET_VERSION ) {
			return;
		}
		self::create_tables();
		self::add_capabilities();
		self::seed_expense_categories();
		update_option( 'wpyogfleet_finance_db_version', WPYOGFLEET_VERSION );
	}

	private static function create_tables() {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix;
		$sql     = array();

		// ── §3 Vehicle financial profile (1:1 with wp_jtb_vehicles.id) ─────────
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_vehicle_finance (
			id                     BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			vehicle_id             BIGINT(20) UNSIGNED NOT NULL,
			purchase_date          DATE DEFAULT NULL,
			purchase_price         DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			initial_investment     DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			owner_capital          DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			estimated_value        DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			financial_opening_date DATE DEFAULT NULL,
			opening_cash           DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			opening_reserve        DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			opening_outstanding_loan DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			depreciation_enabled   TINYINT(1) NOT NULL DEFAULT 0,
			notes                  TEXT,
			created_by             BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY vehicle_id (vehicle_id)
		) $charset;";

		// ── §4 Owner master ───────────────────────────────────────────────────
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_owners (
			id         BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			name       VARCHAR(200) NOT NULL,
			mobile     VARCHAR(20)  DEFAULT '',
			email      VARCHAR(200) DEFAULT '',
			notes      TEXT,
			status     ENUM('active','inactive') NOT NULL DEFAULT 'active',
			created_by BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id)
		) $charset;";

		// ── §4 Dated equity allocation (must total 100% at any date) ───────────
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_vehicle_equity (
			id             BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			vehicle_id     BIGINT(20) UNSIGNED NOT NULL,
			owner_id       BIGINT(20) UNSIGNED NOT NULL,
			percent        DECIMAL(9,6) NOT NULL DEFAULT 0.000000,
			effective_from DATE NOT NULL,
			effective_to   DATE DEFAULT NULL,
			notes          VARCHAR(255) DEFAULT '',
			created_by     BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY vehicle_eff (vehicle_id, effective_from),
			KEY owner_id (owner_id)
		) $charset;";

		// ── §4 Capital contributions / partner advances ───────────────────────
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_capital_contributions (
			id         BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			vehicle_id BIGINT(20) UNSIGNED NOT NULL,
			owner_id   BIGINT(20) UNSIGNED NOT NULL,
			txn_date   DATE NOT NULL,
			amount     DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			type       ENUM('capital','advance','adjustment') NOT NULL DEFAULT 'capital',
			notes      TEXT,
			created_by BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			is_voided  TINYINT(1) NOT NULL DEFAULT 0,
			void_reason TEXT,
			voided_by  BIGINT(20) UNSIGNED DEFAULT NULL,
			voided_at  DATETIME DEFAULT NULL,
			PRIMARY KEY (id),
			KEY vehicle_owner (vehicle_id, owner_id)
		) $charset;";

		// ── §6 Monthly vehicle expenses (NOT booking-linked) ───────────────────
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_vehicle_expenses (
			id              BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			vehicle_id      BIGINT(20) UNSIGNED NOT NULL,
			expense_date    DATE NOT NULL,
			category        VARCHAR(120) NOT NULL DEFAULT '',
			amount          DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			paid_to         VARCHAR(200) DEFAULT '',
			payment_mode    ENUM('cash','upi','bank-transfer','card','other') NOT NULL DEFAULT 'cash',
			source_of_funds ENUM('cash','reserve','owner','other') NOT NULL DEFAULT 'cash',
			reserve_id      BIGINT(20) UNSIGNED DEFAULT NULL,
			paid_by         VARCHAR(200) DEFAULT '',
			notes           TEXT,
			receipt_url     VARCHAR(500) DEFAULT '',
			created_by      BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			is_voided       TINYINT(1) NOT NULL DEFAULT 0,
			void_reason     TEXT,
			voided_by       BIGINT(20) UNSIGNED DEFAULT NULL,
			voided_at       DATETIME DEFAULT NULL,
			PRIMARY KEY (id),
			KEY vehicle_date (vehicle_id, expense_date)
		) $charset;";

		// ── §6 Configurable expense categories ─────────────────────────────────
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_expense_categories (
			id         BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			name       VARCHAR(120) NOT NULL,
			sort_order INT NOT NULL DEFAULT 0,
			is_active  TINYINT(1) NOT NULL DEFAULT 1,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY name (name)
		) $charset;";

		// ── §7 Loan master ─────────────────────────────────────────────────────
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_vehicle_loans (
			id                   BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			vehicle_id           BIGINT(20) UNSIGNED NOT NULL,
			lender               VARCHAR(200) DEFAULT '',
			loan_account_ref     VARCHAR(120) DEFAULT '',
			original_amount      DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			annual_interest_rate DECIMAL(6,3) NOT NULL DEFAULT 0.000,
			tenure_months        INT NOT NULL DEFAULT 0,
			emi_amount           DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			emi_due_day          TINYINT UNSIGNED NOT NULL DEFAULT 1,
			loan_start_date      DATE DEFAULT NULL,
			opening_outstanding  DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			opening_balance_date DATE DEFAULT NULL,
			status               ENUM('active','closed') NOT NULL DEFAULT 'active',
			notes                TEXT,
			created_by           BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY vehicle_id (vehicle_id)
		) $charset;";

		// ── §7 Loan transactions (principal/interest split) ────────────────────
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_loan_transactions (
			id                BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			loan_id           BIGINT(20) UNSIGNED NOT NULL,
			vehicle_id        BIGINT(20) UNSIGNED NOT NULL,
			txn_date          DATE NOT NULL,
			type              ENUM('emi','extra_principal','charge','adjustment','opening') NOT NULL DEFAULT 'emi',
			emi_amount        DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			interest_portion  DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			principal_portion DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			extra_principal   DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			charges           DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			closing_balance   DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			payment_mode      ENUM('cash','upi','bank-transfer','card','other') NOT NULL DEFAULT 'cash',
			notes             TEXT,
			created_by        BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			is_voided         TINYINT(1) NOT NULL DEFAULT 0,
			void_reason       TEXT,
			voided_by         BIGINT(20) UNSIGNED DEFAULT NULL,
			voided_at         DATETIME DEFAULT NULL,
			PRIMARY KEY (id),
			KEY loan_date (loan_id, txn_date),
			KEY vehicle_date (vehicle_id, txn_date)
		) $charset;";

		// ── §8 Cash reserves ────────────────────────────────────────────────────
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_reserves (
			id              BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			vehicle_id      BIGINT(20) UNSIGNED NOT NULL,
			name            VARCHAR(120) NOT NULL DEFAULT 'General',
			opening_balance DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			balance         DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			status          ENUM('active','inactive') NOT NULL DEFAULT 'active',
			created_by      BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY vehicle_id (vehicle_id)
		) $charset;";

		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_reserve_movements (
			id                BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			reserve_id        BIGINT(20) UNSIGNED NOT NULL,
			vehicle_id        BIGINT(20) UNSIGNED NOT NULL,
			txn_date          DATE NOT NULL,
			type              ENUM('allocate','release','spend') NOT NULL DEFAULT 'allocate',
			amount            DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			linked_expense_id BIGINT(20) UNSIGNED DEFAULT NULL,
			notes             TEXT,
			created_by        BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			is_voided         TINYINT(1) NOT NULL DEFAULT 0,
			void_reason       TEXT,
			voided_by         BIGINT(20) UNSIGNED DEFAULT NULL,
			voided_at         DATETIME DEFAULT NULL,
			PRIMARY KEY (id),
			KEY reserve_date (reserve_id, txn_date),
			KEY vehicle_date (vehicle_id, txn_date)
		) $charset;";

		// ── §9 RD / shared investments ──────────────────────────────────────────
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_rd_accounts (
			id             BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			bank           VARCHAR(200) DEFAULT '',
			name           VARCHAR(200) NOT NULL,
			reference      VARCHAR(120) DEFAULT '',
			start_date     DATE DEFAULT NULL,
			expected_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			frequency      ENUM('monthly','quarterly','other') NOT NULL DEFAULT 'monthly',
			maturity_date  DATE DEFAULT NULL,
			interest_rate  DECIMAL(6,3) NOT NULL DEFAULT 0.000,
			current_balance DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			is_shared      TINYINT(1) NOT NULL DEFAULT 0,
			status         ENUM('active','matured','closed') NOT NULL DEFAULT 'active',
			notes          TEXT,
			created_by     BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id)
		) $charset;";

		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_rd_vehicle_allocations (
			id                  BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			rd_id               BIGINT(20) UNSIGNED NOT NULL,
			vehicle_id          BIGINT(20) UNSIGNED NOT NULL,
			monthly_contribution DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY rd_vehicle (rd_id, vehicle_id)
		) $charset;";

		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_rd_transactions (
			id          BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			rd_id       BIGINT(20) UNSIGNED NOT NULL,
			vehicle_id  BIGINT(20) UNSIGNED DEFAULT NULL,
			txn_date    DATE NOT NULL,
			type        ENUM('contribution','withdrawal','interest','maturity','transfer','adjustment') NOT NULL DEFAULT 'contribution',
			amount      DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			notes       TEXT,
			created_by  BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			is_voided   TINYINT(1) NOT NULL DEFAULT 0,
			void_reason TEXT,
			voided_by   BIGINT(20) UNSIGNED DEFAULT NULL,
			voided_at   DATETIME DEFAULT NULL,
			PRIMARY KEY (id),
			KEY rd_date (rd_id, txn_date),
			KEY vehicle_date (vehicle_id, txn_date)
		) $charset;";

		// ── §11 Owner withdrawals ────────────────────────────────────────────────
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_owner_withdrawals (
			id           BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			vehicle_id   BIGINT(20) UNSIGNED NOT NULL,
			owner_id     BIGINT(20) UNSIGNED NOT NULL,
			txn_date     DATE NOT NULL,
			amount       DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			payment_mode ENUM('cash','upi','bank-transfer','card','other') NOT NULL DEFAULT 'cash',
			type         ENUM('withdrawal','advance','adjustment') NOT NULL DEFAULT 'withdrawal',
			notes        TEXT,
			created_by   BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			is_voided    TINYINT(1) NOT NULL DEFAULT 0,
			void_reason  TEXT,
			voided_by    BIGINT(20) UNSIGNED DEFAULT NULL,
			voided_at    DATETIME DEFAULT NULL,
			PRIMARY KEY (id),
			KEY vehicle_owner_date (vehicle_id, owner_id, txn_date)
		) $charset;";

		// ── §15 Monthly closing (per vehicle-month snapshot) ──────────────────────
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_financial_closings (
			id              BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			vehicle_id      BIGINT(20) UNSIGNED NOT NULL,
			period_year     SMALLINT UNSIGNED NOT NULL,
			period_month    TINYINT UNSIGNED NOT NULL,
			status          ENUM('open','closed') NOT NULL DEFAULT 'open',
			opening_cash    DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			closing_cash    DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			revenue         DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			cash_collected  DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			operating_expenses DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			interest_paid   DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			principal_paid  DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			reserve_allocated DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			rd_contributed  DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			distributable   DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			snapshot        LONGTEXT,
			closed_by       BIGINT(20) UNSIGNED DEFAULT NULL,
			closed_at       DATETIME DEFAULT NULL,
			reopened_reason TEXT,
			reopened_by     BIGINT(20) UNSIGNED DEFAULT NULL,
			reopened_at     DATETIME DEFAULT NULL,
			created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY vehicle_period (vehicle_id, period_year, period_month)
		) $charset;";

		// ── §6 Recurring templates + pending-confirmation ─────────────────────────
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_recurring_templates (
			id                    BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			vehicle_id            BIGINT(20) UNSIGNED NOT NULL,
			type                  ENUM('expense','emi','rd','salary','union','other') NOT NULL DEFAULT 'expense',
			category              VARCHAR(120) DEFAULT '',
			expected_amount       DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			due_day               TINYINT UNSIGNED NOT NULL DEFAULT 1,
			frequency             ENUM('monthly','quarterly','yearly') NOT NULL DEFAULT 'monthly',
			is_active             TINYINT(1) NOT NULL DEFAULT 1,
			last_generated_period VARCHAR(7) DEFAULT '',
			notes                 TEXT,
			created_by            BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY vehicle_id (vehicle_id)
		) $charset;";

		// §3 On-road price breakup — every line that made up the acquisition
		// cost (vehicle cost, TCS, RTO, permit, insurance, accessories...).
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_vehicle_cost_items (
			id          BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			vehicle_id  BIGINT(20) UNSIGNED NOT NULL,
			label       VARCHAR(160) NOT NULL DEFAULT '',
			amount      DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			kind        ENUM('capital','expense') NOT NULL DEFAULT 'capital',
			sort_order  INT NOT NULL DEFAULT 0,
			notes       TEXT,
			created_by  BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY vehicle_id (vehicle_id)
		) $charset;";

		// §7 Planned EMI amortisation schedule, generated from the loan terms.
		// Actual payments live in jff_loan_transactions and link back by id.
		$sql[] = "CREATE TABLE IF NOT EXISTS {$p}jff_loan_schedule (
			id               BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			loan_id          BIGINT(20) UNSIGNED NOT NULL,
			installment_no   INT NOT NULL DEFAULT 0,
			due_date         DATE DEFAULT NULL,
			opening_balance  DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			emi_amount       DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			interest_portion DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			principal_portion DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			closing_balance  DECIMAL(14,2) NOT NULL DEFAULT 0.00,
			status           ENUM('due','paid') NOT NULL DEFAULT 'due',
			txn_id           BIGINT(20) UNSIGNED DEFAULT NULL,
			created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY loan_id (loan_id),
			KEY due_date (due_date)
		) $charset;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( $sql as $query ) {
			dbDelta( $query );
		}
	}

	/**
	 * Add finance capabilities additively. Existing roles/caps are never
	 * removed — admins get full finance control, booking staff get entry rights.
	 */
	private static function add_capabilities() {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( 'wpyogfleet_finance_admin' );
			$admin->add_cap( 'wpyogfleet_finance_entry' );
			$admin->add_cap( 'wpyogfleet_finance_withdraw' );
		}
		$staff = get_role( 'wpyogfleet_staff' );
		if ( $staff ) {
			// Staff may record authorised entries (expenses, EMI, RD) but not
			// ownership, capital, closing or withdrawals unless granted.
			$staff->add_cap( 'wpyogfleet_finance_entry' );
		}
	}

	/** Seed the §6 default expense categories (only when the table is empty). */
	private static function seed_expense_categories() {
		global $wpdb;
		$t = $wpdb->prefix . 'jff_expense_categories';
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $count > 0 ) {
			return;
		}
		$defaults = array(
			'Driver salary', 'Airport union fee', 'Railway station union fee',
			'Servicing and maintenance', 'Mechanical repairs', 'Tyres and batteries',
			'Vehicle insurance', 'Road tax', 'Permit and fitness charges',
			'Parking / garage', 'Miscellaneous vehicle expenses',
		);
		$i = 0;
		foreach ( $defaults as $name ) {
			$wpdb->insert( $t, array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				'name'       => $name,
				'sort_order' => $i++,
				'is_active'  => 1,
			) );
		}
	}
}
