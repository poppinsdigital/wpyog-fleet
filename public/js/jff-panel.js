/**
 * Jagat Fleet Finance — admin panel UI.
 *
 * Injects a "Vehicle Finance" item + view into the existing WPYog Fleet panel
 * and drives it from the finance REST API (cookie + REST nonce). The finance
 * module is backend/admin only — there is no mobile client.
 */
(function () {
  'use strict';
  var CFG = window.JFFPANEL;
  if (!CFG) return;

  // ===================================================================== utils
  var CUR = CFG.currency || '₹';
  function money(v) { return CUR + Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function compact(v) {
    var n = Number(v || 0), a = Math.abs(n);
    if (a >= 1e7) return CUR + (n / 1e7).toFixed(2) + ' Cr';
    if (a >= 1e5) return CUR + (n / 1e5).toFixed(2) + ' L';
    if (a >= 1e3) return CUR + (n / 1e3).toFixed(1) + 'k';
    return money(v);
  }
  function pct(v) { var n = Number(v || 0); return (Math.round(n * 100) / 100).toString(); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function el(id) { return document.getElementById(id); }
  function today() { return new Date().toISOString().slice(0, 10); }
  function fmtDate(d) {
    if (!d) return '';
    var p = String(d).slice(0, 10).split('-');
    return p.length === 3 ? (p[2] + ' ' + MONTHS[+p[1]] + ' ' + p[0]) : String(d);
  }
  var MONTHS = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

  function api(path, opts) {
    opts = opts || {};
    opts.headers = Object.assign({ 'X-WP-Nonce': CFG.nonce, 'Content-Type': 'application/json' }, opts.headers || {});
    opts.credentials = 'same-origin';
    return fetch(CFG.rest + path, opts).then(function (r) {
      return r.json().then(function (b) { if (!r.ok) throw new Error((b && b.message) || 'Request failed'); return b; });
    });
  }
  function post(p, body) { return api(p, { method: 'POST', body: JSON.stringify(body) }); }
  function inMonth(d) { return d && String(d).slice(0, 7) === (state.year + '-' + String(state.month).padStart(2, '0')); }
  function vehicleName(id) {
    var v = CFG.vehicles.filter(function (x) { return String(x.id) === String(id); })[0];
    return v ? v.name : 'Vehicle';
  }

  // ===================================================================== state
  var NOW = new Date();
  var state = {
    vehicle: CFG.vehicles[0] ? CFG.vehicles[0].id : null,
    year: NOW.getFullYear(), month: NOW.getMonth() + 1,
    view: 'overview',
    meta: { owners: [], categories: [] },
    summary: null, statement: null, funding: null, matrix: null,
    expenses: [], loanTxns: [], reserveMoves: [], rdTxns: [], withdrawals: [], capital: [],
    reserves: [], rds: [], lifetime: null,
    ownerSel: null,
    ownerFilter: { vehicle: 0, period: 'lifetime', year: NOW.getFullYear(), month: NOW.getMonth() + 1 },
    loaded: false
  };

  // ============================================================ nav + view host
  function injectNav() {
    var nav = document.querySelector('.jtbfe-nav');
    var content = document.querySelector('.jtbfe-content');
    if (!nav || !content || el('jtbfe-nav-finance')) return;

    var a = document.createElement('a');
    a.className = 'jtbfe-nav__item'; a.id = 'jtbfe-nav-finance';
    a.setAttribute('data-view', 'finance'); a.href = '#';
    a.innerHTML = '<svg class="jtbfe-nav__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 1v22M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg> Vehicle Finance';
    nav.appendChild(a);

    var sec = document.createElement('section');
    sec.className = 'jtbfe-view'; sec.id = 'jtbfe-view-finance';
    sec.innerHTML = '<div id="jff-root"><div class="jtbfe-loading"><div class="jtbfe-spinner"></div></div></div>';
    content.appendChild(sec);

    a.addEventListener('click', function () {
      setTimeout(function () { var t = el('jtbfe-view-title'); if (t) t.textContent = 'Vehicle Finance'; }, 0);
      if (!state.loaded) loadAll();
    });
  }

  // ====================================================================== data
  function loadMeta() {
    return api('/finance/meta').then(function (m) {
      state.meta.owners = m.owners || [];
      state.meta.categories = m.categories || [];
    }).catch(function () {});
  }

  function loadVehicle() {
    var v = state.vehicle;
    if (!v) { render(); return Promise.resolve(); }
    var root = el('jff-root'); if (root) root.classList.add('is-loading');
    var q = '?year=' + state.year + '&month=' + state.month;
    return Promise.all([
      api('/finance/vehicles/' + v + '/summary'),
      api('/finance/vehicles/' + v + '/monthly-statement' + q),
      api('/finance/vehicle-expenses?vehicle_id=' + v + '&year=' + state.year + '&month=' + state.month),
      api('/finance/vehicles/' + v + '/reserves').catch(function () { return []; }),
      api('/finance/rd').catch(function () { return []; }),
      api('/finance/withdrawals?vehicle_id=' + v).catch(function () { return []; }),
      api('/finance/vehicles/' + v + '/capital').catch(function () { return []; }),
      api('/finance/vehicles/' + v + '/funding').catch(function () { return null; })
    ]).then(function (r) {
      state.summary = r[0]; state.statement = r[1]; state.expenses = r[2] || [];
      state.reserves = r[3] || []; state.rds = r[4] || [];
      state.withdrawals = (r[5] || []).filter(function (w) { return inMonth(w.txn_date); });
      state.capital = (r[6] || []).filter(function (c) { return !(c.is_voided == 1); });
      state.funding = r[7];
      state.lifetime = null;
      var loans = state.summary.loans || [];
      return Promise.all([
        Promise.all(loans.map(function (l) { return api('/finance/loans/' + l.id + '/transactions').catch(function () { return []; }); })),
        Promise.all(state.reserves.map(function (rv) { return api('/finance/reserves/' + rv.id + '/movements').catch(function () { return []; }); })),
        Promise.all(state.rds.map(function (rd) { return api('/finance/rd/' + rd.id + '/transactions').catch(function () { return []; }); }))
      ]).then(function (L) {
        state.loanTxns = [].concat.apply([], L[0]).filter(function (t) { return inMonth(t.txn_date); });
        state.reserveMoves = [].concat.apply([], L[1]).filter(function (t) { return inMonth(t.txn_date); });
        state.rdTxns = [].concat.apply([], L[2]).filter(function (t) { return String(t.vehicle_id) === String(v) && inMonth(t.txn_date); });
        render();
      });
    }).catch(function (e) {
      if (root) { root.classList.remove('is-loading'); root.innerHTML = emptyState('Could not load finance data', esc(e.message)); }
    });
  }
  function loadAll() { state.loaded = true; loadMeta().then(loadVehicle); }
  function reload() { return loadVehicle(); }

  // ================================================================= ui atoms
  function kpi(label, value, tone, sub) {
    return '<div class="jff-kpi jff-kpi--' + tone + '">' +
      '<div class="jff-kpi__label">' + esc(label) + '</div>' +
      '<div class="jff-kpi__val">' + value + '</div>' +
      (sub ? '<div class="jff-kpi__sub">' + sub + '</div>' : '') + '</div>';
  }
  function chip(label, value) {
    return '<div class="jff-bchip"><span>' + esc(label) + '</span><b>' + value + '</b></div>';
  }
  function card(title, inner, actions) {
    return '<section class="jff-card">' +
      '<header class="jff-card__head"><h3>' + title + '</h3>' + (actions || '') + '</header>' +
      '<div class="jff-card__body">' + inner + '</div></section>';
  }
  function rows(list) {
    return '<table class="jff-tbl">' + list.map(function (r) {
      var cls = r[2] ? ' class="is-strong"' : '';
      return '<tr' + cls + '><td>' + r[0] + '</td><td class="num">' + r[1] + '</td></tr>';
    }).join('') + '</table>';
  }
  function emptyState(title, msg, actionHtml) {
    return '<div class="jff-empty"><div class="jff-empty__t">' + esc(title) + '</div>' +
      '<div class="jff-empty__m">' + esc(msg) + '</div>' + (actionHtml || '') + '</div>';
  }

  // =================================================================== render
  function render() {
    var root = el('jff-root'); if (!root) return;
    root.classList.remove('is-loading');
    if (!CFG.vehicles.length) {
      root.innerHTML = emptyState('No company-owned vehicles', 'Finance tracks company-owned vehicles. Add one under Vehicles first.');
      return;
    }
    var html = toolbar();
    if (state.view === 'lifetime') html += '<div id="jff-lifewrap" class="jff-stack"><div class="jtbfe-loading"><div class="jtbfe-spinner"></div></div></div>';
    else if (state.view === 'owners') html += ownersWrap();
    else html += overview();
    root.innerHTML = html;
    wire();
    bindTxnActions();
    if (state.view === 'lifetime') loadLifetime();
    if (state.view === 'owners') loadOwnerDash();
  }

  function toolbar() {
    var h = '<div class="jff-bar">';
    h += '<div class="jff-bar__left">';
    if (state.view !== 'owners') {
      h += '<select class="jff-select" id="jff-veh" aria-label="Vehicle">' + CFG.vehicles.map(function (v) {
        return '<option value="' + v.id + '"' + (v.id === state.vehicle ? ' selected' : '') + '>' + esc(v.name) + '</option>';
      }).join('') + '</select>';
    }
    if (state.view === 'overview') {
      h += '<div class="jff-month"><button class="jff-ibtn" id="jff-prev" title="Previous month">‹</button>' +
        '<span>' + MONTHS[state.month] + ' ' + state.year + '</span>' +
        '<button class="jff-ibtn" id="jff-next" title="Next month">›</button></div>';
      var closed = !!(state.statement && state.statement.closed);
      h += '<span class="jff-status ' + (closed ? 'is-closed' : 'is-open') + '">' +
        (closed ? 'Closed' : 'Open') + '</span>';
    }
    h += '</div>';
    h += '<div class="jff-tabs">' +
      tab('overview', 'Month') + tab('lifetime', 'Lifetime') + tab('owners', 'Owners') + '</div>';
    h += '<div class="jff-bar__right">';
    if (state.view === 'overview' && (CFG.caps.entry || CFG.caps.admin)) {
      h += '<button class="jff-btn jff-btn--primary" id="jff-add">+ Add transaction</button>';
    }
    h += '<button class="jff-btn" id="jff-manage">Manage</button>';
    h += '</div></div>';
    return h;
  }
  function tab(v, label) {
    return '<button class="jff-tab' + (state.view === v ? ' is-active' : '') + '" data-pview="' + v + '">' + label + '</button>';
  }

  // ================================================================= overview
  function overview() {
    var s = state.statement, sum = state.summary;
    var rp = (s && s.revenue_profit) || {}, cf = (s && s.cash_flow) || {}, own = (s && s.ownership) || { owners: [] };
    var h = '<div class="jff-stack">';

    h += setupCard();

    // Primary KPIs
    h += '<div class="jff-kpis">' +
      kpi('Net cash this month', compact(cf.net_cash_generated), cf.net_cash_generated >= 0 ? 'good' : 'bad', 'collected ' + compact(cf.cash_collected)) +
      kpi('Profit after financing', compact(rp.profit_after_financing), rp.profit_after_financing >= 0 ? 'brand' : 'bad', 'revenue ' + compact(rp.revenue)) +
      kpi('Distributable cash', compact(cf.distributable), cf.distributable >= 0 ? 'good' : 'warn', 'to owners') +
      kpi('Loan outstanding', compact(sum && sum.outstanding_loan), 'warn', 'interest ' + compact(rp.loan_interest)) +
      '</div>';

    // Secondary balances
    h += '<div class="jff-bchips">' +
      chip('Reserve', compact(sum && sum.reserve_balance)) +
      chip('RD / investment', compact(sum && sum.rd_balance)) +
      chip('Owner capital in', compact(investedTotal())) +
      chip('Trips', String(rp.trips || 0)) +
      '</div>';

    // Statements
    h += '<div class="jff-grid2">';
    h += card('Revenue &amp; profit', rows([
      ['Revenue earned <span class="jff-hint">ex-GST</span>', money(rp.revenue)],
      ['Direct trip expenses', money(rp.direct_trip_expenses)],
      ['Operating expenses', money(rp.monthly_operating_expenses)],
      ['Operating profit', money(rp.operating_profit_before_fin), true],
      ['Loan interest', money(rp.loan_interest)],
      ['Profit after financing', money(rp.profit_after_financing), true]
    ]));
    h += card('Cash flow', rows([
      ['Cash collected', money(cf.cash_collected)],
      ['Operating paid', money(cf.operating_paid)],
      ['EMI &amp; loan paid', money(cf.emi_and_loan_paid)],
      ['Net cash generated', money(cf.net_cash_generated), true],
      ['RD contribution', money(cf.rd_contribution)],
      ['Reserve allocated', money(cf.reserve_allocated)],
      ['Distributable', money(cf.distributable), true]
    ]));
    h += '</div>';

    // What the vehicle cost and who paid for it
    h += fundingCard();

    // Ownership & investment mapping — the configuration surface
    h += ownershipCard(own, sum);

    h += loansCard();

    h += transactionsCard();
    h += '</div>';
    return h;
  }

  function investedTotal() {
    return (state.capital || []).reduce(function (s, c) { return c.type !== 'adjustment' ? s + Number(c.amount) : s; }, 0);
  }

  /** §4 Owner share + investment mapping for this car, with a Configure action. */
  function ownershipCard(own, sum) {
    var equity = (sum && sum.equity) || [];
    var balances = (sum && sum.owner_balances) || [];
    var entitle = {}; (own.owners || []).forEach(function (o) { entitle[o.owner_id] = o.entitlement; });
    var bal = {}; balances.forEach(function (b) { bal[b.owner_id] = b; });

    var byOwner = {};
    equity.forEach(function (e) { byOwner[e.owner_id] = { name: e.owner_name, percent: Number(e.percent), total: 0, rows: [] }; });
    (state.capital || []).forEach(function (c) {
      var k = c.owner_id;
      if (!byOwner[k]) byOwner[k] = { name: c.owner_name || 'Owner', percent: null, total: 0, rows: [] };
      if (c.type !== 'adjustment') byOwner[k].total += Number(c.amount);
      byOwner[k].rows.push({ d: c.txn_date, a: Number(c.amount), t: c.type });
    });
    var ids = Object.keys(byOwner);

    var action = CFG.caps.admin ? '<button class="jff-btn jff-btn--sm" id="jff-config">Configure</button>' : '';

    if (!ids.length) {
      return card('Ownership &amp; investment',
        emptyState('No owners set for this car',
          'Add owners, give each a share %, and record what they invested in this car.',
          CFG.caps.admin ? '<button class="jff-btn jff-btn--primary" id="jff-config2">Set up ownership</button>' : ''),
        action);
    }

    var totalInv = ids.reduce(function (s, k) { return s + byOwner[k].total; }, 0);
    var body = '<div class="jff-xscroll"><table class="jff-tbl jff-tbl--grid"><thead><tr>' +
      '<th>Owner</th><th class="num">Share</th><th class="num">Invested in this car</th>' +
      '<th class="num">Entitlement <span class="jff-hint">this month</span></th><th class="num">Unwithdrawn</th>' +
      '</tr></thead><tbody>';
    ids.forEach(function (k) {
      var o = byOwner[k];
      o.rows.sort(function (a, b) { return (b.d || '').localeCompare(a.d || ''); });
      var hist = o.rows.length
        ? o.rows.map(function (r) { return fmtDate(r.d) + ' · ' + money(r.a) + (r.t && r.t !== 'capital' ? ' (' + esc(r.t) + ')' : ''); }).join('  •  ')
        : 'no investment recorded yet';
      body += '<tr><td><b>' + esc(o.name) + '</b><div class="jff-sub">' + esc(hist) + '</div></td>' +
        '<td class="num">' + (o.percent != null ? '<span class="jff-pill">' + pct(o.percent) + '%</span>' : '—') + '</td>' +
        '<td class="num"><b>' + money(o.total) + '</b></td>' +
        '<td class="num">' + money(entitle[k] || 0) + '</td>' +
        '<td class="num">' + money(bal[k] ? bal[k].unwithdrawn : 0) + '</td></tr>';
    });
    body += '<tr class="is-total"><td>Total</td><td class="num"></td><td class="num">' + money(totalInv) + '</td>' +
      '<td class="num">' + money((own.distributable) || 0) + '</td><td class="num"></td></tr>';
    body += '</tbody></table></div>';
    return card('Ownership &amp; investment <span class="jff-hint">who owns and who put money in</span>', body, action);
  }

  /*
   * Every ledger row carries `t` (its kind) and `id` so the row's own buttons
   * know which endpoint to call. VOIDABLE maps a kind to that endpoint and to
   * the capability that may use it, which keeps the markup and the handler
   * reading from one table instead of two parallel switch statements.
   *
   * Only vehicle expenses have an update route, so only they get Edit. The
   * other kinds are corrected the way a ledger normally is: void the wrong
   * row, then add the right one, which leaves the mistake on the record.
   */
  var VOIDABLE = {
    expense:    { path: '/finance/vehicle-expenses/',  cap: 'entry',    label: 'expense' },
    emi:        { path: '/finance/loan-transactions/', cap: 'entry',    label: 'EMI / loan payment' },
    reserve:    { path: '/finance/reserve-movements/', cap: 'entry',    label: 'reserve movement' },
    rd:         { path: '/finance/rd-transactions/',   cap: 'entry',    label: 'RD transaction' },
    withdrawal: { path: '/finance/withdrawals/',       cap: 'withdraw', label: 'owner payout' },
    capital:    { path: '/finance/capital/',           cap: 'admin',    label: 'owner investment' }
  };
  function mayVoid(kind) {
    var v = VOIDABLE[kind];
    return !!v && (CFG.caps.admin || CFG.caps[v.cap]);
  }

  function transactionsCard() {
    var tx = [];
    state.loanTxns.forEach(function (t) { tx.push({ t: 'emi', id: t.id, d: t.txn_date, k: 'EMI / loan', s: 'interest ' + money(t.interest_portion) + ' · principal ' + money(t.principal_portion), a: Number(t.emi_amount) + Number(t.extra_principal) + Number(t.charges), c: 'amber' }); });
    state.expenses.forEach(function (e) { tx.push({ t: 'expense', id: e.id, row: e, d: e.expense_date, k: e.category, s: 'expense' + (e.paid_to ? ' · ' + e.paid_to : '') + (e.source_of_funds && e.source_of_funds !== 'cash' ? ' · from ' + e.source_of_funds : ''), a: Number(e.amount), c: 'red' }); });
    state.reserveMoves.forEach(function (m) { tx.push({ t: 'reserve', id: m.id, d: m.txn_date, k: 'Reserve ' + m.type, s: 'cash reserve', a: Number(m.amount), c: 'blue' }); });
    state.rdTxns.forEach(function (m) { tx.push({ t: 'rd', id: m.id, d: m.txn_date, k: 'RD ' + m.type, s: 'investment', a: Number(m.amount), c: 'indigo' }); });
    state.withdrawals.forEach(function (w) { tx.push({ t: 'withdrawal', id: w.id, d: w.txn_date, k: 'Withdrawal · ' + (w.owner_name || ''), s: 'owner payout', a: Number(w.amount), c: 'green' }); });
    state.capital.filter(function (c) { return inMonth(c.txn_date); }).forEach(function (c) { tx.push({ t: 'capital', id: c.id, d: c.txn_date, k: 'Investment · ' + (c.owner_name || ''), s: 'owner capital in', a: Number(c.amount), c: 'violet' }); });
    tx.sort(function (a, b) { return (b.d || '').localeCompare(a.d || ''); });

    var title = 'Transactions <span class="jff-hint">' + MONTHS[state.month] + ' ' + state.year + '</span>';
    if (!tx.length) {
      return card(title, emptyState('Nothing recorded this month', 'Use “Add transaction” to record an expense, EMI, reserve move, RD or payout.'));
    }

    // A closed month's entitlements are a frozen snapshot, so changing a
    // figure underneath it would put the statement and the money owed out of
    // step. The server refuses it too; this only keeps the buttons honest.
    var closed = !!(state.statement && state.statement.closed);
    var note = closed
      ? '<p class="jff-note">' + MONTHS[state.month] + ' ' + state.year + ' is closed, so these entries are locked. Reopen the month from <b>Manage</b> to correct one.</p>'
      : '';

    var body = note + '<table class="jff-tbl jff-tbl--grid"><tbody>' + tx.map(function (r) {
      var acts = '';
      if (!closed && r.id) {
        if ('expense' === r.t && (CFG.caps.admin || CFG.caps.entry)) {
          acts += '<button type="button" class="jff-rowbtn" data-edit="' + r.id + '">Edit</button>';
        }
        if (mayVoid(r.t)) {
          acts += '<button type="button" class="jff-rowbtn jff-rowbtn--danger" data-void="' + r.id + '" data-kind="' + r.t + '">Void</button>';
        }
      }
      return '<tr><td class="jff-date">' + fmtDate(r.d) + '</td>' +
        '<td><span class="jff-dot jff-dot--' + r.c + '"></span><b>' + esc(r.k) + '</b><div class="jff-sub">' + esc(r.s) + '</div></td>' +
        '<td class="num">' + money(r.a) + '</td>' +
        '<td class="jff-rowacts">' + acts + '</td></tr>';
    }).join('') + '</tbody></table>';
    return card(title, body);
  }

  /** Wired after every render, since the table is rebuilt each time. */
  function bindTxnActions() {
    var root = el('jff-root'); if (!root) return;
    root.querySelectorAll('[data-void]').forEach(function (b) {
      b.onclick = function () { voidEntry(b.getAttribute('data-kind'), b.getAttribute('data-void')); };
    });
    root.querySelectorAll('[data-edit]').forEach(function (b) {
      b.onclick = function () {
        var id = b.getAttribute('data-edit');
        var row = state.expenses.filter(function (e) { return String(e.id) === String(id); })[0];
        if (row) { formExpense(row); }
      };
    });
  }

  function voidEntry(kind, id) {
    var cfg = VOIDABLE[kind];
    if (!cfg || !mayVoid(kind)) { return; }
    modal('Void this ' + esc(cfg.label) + '?',
      '<p class="jff-note">The entry stays on the record, struck off and excluded from every total. ' +
      'It cannot be un-voided, so add a corrected entry afterwards if you need one.</p>' +
      fld('Reason', 'reason', 'text', '', 'optional, kept in the audit log'),
      function (d) { return post(cfg.path + id + '/void', { reason: d.reason || '' }).then(ok('Entry voided')); },
      'Void entry');
  }

  // ================================================================= lifetime
  function loadLifetime() {
    var w = el('jff-lifewrap'); if (!w) return;
    if (state.lifetime) { w.innerHTML = lifetimeHtml(state.lifetime); return; }
    api('/finance/vehicles/' + state.vehicle + '/lifetime').then(function (d) {
      state.lifetime = d; w.innerHTML = lifetimeHtml(d);
    }).catch(function (e) { w.innerHTML = emptyState('Could not load lifetime data', esc(e.message)); });
  }
  function lifetimeHtml(d) {
    var m = d.metrics || {}, mo = d.months || [];
    var h = '<div class="jff-kpis">' +
      kpi('Cumulative profit', compact(m.cumulative_profit), m.cumulative_profit >= 0 ? 'brand' : 'bad', 'revenue ' + compact(m.cumulative_revenue)) +
      kpi('Net cash (life)', compact(m.cumulative_net_cash), m.cumulative_net_cash >= 0 ? 'good' : 'bad', 'interest ' + compact(m.total_interest)) +
      kpi('Estimated equity', compact(m.estimated_equity), 'good', 'value ' + compact(m.estimated_value)) +
      kpi('ROI', (m.roi_percent == null ? '—' : pct(m.roi_percent) + '%'), 'brand', 'on ' + compact(m.original_investment)) +
      '</div>';
    h += '<div class="jff-bchips">' +
      chip('Owner capital', compact(m.owner_capital)) + chip('Loan financed', compact(m.total_loan_financed)) +
      chip('Principal repaid', compact(m.total_principal_repaid)) + chip('Outstanding', compact(m.current_outstanding_loan)) +
      chip('Reserve', compact(m.reserve_balance)) + chip('RD', compact(m.rd_balance)) +
      chip('Withdrawn', compact(m.total_withdrawals)) + chip('Unwithdrawn', compact(m.unwithdrawn)) +
      '</div>';

    if (!mo.length) return '<div class="jff-stack">' + h + card('History', emptyState('No history yet', 'Record trips and expenses to build the monthly history.')) + '</div>';

    var max = mo.reduce(function (x, e) { return Math.max(x, Math.abs(Number(e.revenue)), Math.abs(Number(e.profit))); }, 1);
    var chart = '<div class="jff-chart">' + mo.map(function (e) {
      var rh = Math.max(2, Math.round(Math.abs(Number(e.revenue)) / max * 92));
      var ph = Math.max(1, Math.round(Math.abs(Number(e.profit)) / max * 92));
      return '<div class="jff-cbar" title="' + MONTHS[e.month] + ' ' + e.year + ' — revenue ' + money(e.revenue) + ', profit ' + money(e.profit) + '">' +
        '<div class="jff-cbar__stack"><i class="rev" style="height:' + rh + 'px"></i><i class="prof' + (Number(e.profit) < 0 ? ' neg' : '') + '" style="height:' + ph + 'px"></i></div>' +
        '<span>' + MONTHS[e.month] + '</span></div>';
    }).join('') + '</div>';

    var hist = '<div class="jff-xscroll"><table class="jff-tbl jff-tbl--grid"><thead><tr><th>Month</th><th class="num">Revenue</th><th class="num">Expenses</th><th class="num">Profit</th><th class="num">Net cash</th><th class="num">Closing loan</th></tr></thead><tbody>' +
      mo.slice().reverse().map(function (e) {
        return '<tr><td>' + MONTHS[e.month] + ' ' + e.year + '</td><td class="num">' + money(e.revenue) + '</td><td class="num">' + money(e.expenses) +
          '</td><td class="num">' + money(e.profit) + '</td><td class="num">' + money(e.net_cash) + '</td><td class="num">' + money(e.closing_loan) + '</td></tr>';
      }).join('') + '</tbody></table></div>';

    return '<div class="jff-stack">' + h +
      card('Revenue &amp; profit by month <span class="jff-legend"><i class="rev"></i>revenue <i class="prof"></i>profit</span>', chart) +
      card('Monthly history', hist) + '</div>';
  }

  // =================================================================== owners
  function ownersWrap() {
    var owners = state.meta.owners || [];
    if (!owners.length) {
      return '<div class="jff-stack">' + card('Owners', emptyState('No owners yet', 'Add owners from a car’s Ownership & investment configuration.')) + '</div>';
    }
    if (!state.ownerSel) state.ownerSel = owners[0].id;
    var f = state.ownerFilter;
    var h = '<div class="jff-stack"><div class="jff-filters">';
    h += '<label>Owner<select class="jff-select" id="jff-owner">' + owners.map(function (o) {
      return '<option value="' + o.id + '"' + (String(o.id) === String(state.ownerSel) ? ' selected' : '') + '>' + esc(o.name) + '</option>';
    }).join('') + '</select></label>';
    h += '<label>Vehicle<select class="jff-select" id="jff-ov"><option value="0">All vehicles</option>' + CFG.vehicles.map(function (v) {
      return '<option value="' + v.id + '"' + (String(v.id) === String(f.vehicle) ? ' selected' : '') + '>' + esc(v.name) + '</option>';
    }).join('') + '</select></label>';
    h += '<label>Period<select class="jff-select" id="jff-operiod">' +
      [['lifetime', 'Lifetime'], ['year', 'Yearly'], ['month', 'Monthly']].map(function (p) {
        return '<option value="' + p[0] + '"' + (f.period === p[0] ? ' selected' : '') + '>' + p[1] + '</option>';
      }).join('') + '</select></label>';
    if (f.period !== 'lifetime') h += '<label>Year<input type="number" class="jff-select" id="jff-oyear" value="' + f.year + '" style="width:100px"></label>';
    if (f.period === 'month') h += '<label>Month<select class="jff-select" id="jff-omonth">' + MONTHS.map(function (m, i) { return i ? '<option value="' + i + '"' + (i === f.month ? ' selected' : '') + '>' + m + '</option>' : ''; }).join('') + '</select></label>';
    h += '</div><div id="jff-ownerdash"><div class="jtbfe-loading"><div class="jtbfe-spinner"></div></div></div>';
    h += '<div id="jff-matrix"></div></div>';
    return h;
  }
  function loadOwnerDash() {
    var f = state.ownerFilter;
    if (el('jff-owner')) el('jff-owner').onchange = function () { state.ownerSel = this.value; render(); };
    if (el('jff-ov')) el('jff-ov').onchange = function () { f.vehicle = parseInt(this.value, 10); render(); };
    if (el('jff-operiod')) el('jff-operiod').onchange = function () { f.period = this.value; render(); };
    if (el('jff-oyear')) el('jff-oyear').onchange = function () { f.year = parseInt(this.value, 10) || NOW.getFullYear(); render(); };
    if (el('jff-omonth')) el('jff-omonth').onchange = function () { f.month = parseInt(this.value, 10); render(); };
    var wrap = el('jff-ownerdash'); if (!wrap || !state.ownerSel) return;
    var q = '?vehicle_id=' + f.vehicle;
    if (f.period === 'year') q += '&year=' + f.year;
    if (f.period === 'month') q += '&year=' + f.year + '&month=' + f.month;
    loadMatrix();
    api('/finance/owners/' + state.ownerSel + '/dashboard' + q)
      .then(function (d) { wrap.innerHTML = ownerDashHtml(d); })
      .catch(function (e) { wrap.innerHTML = emptyState('Could not load owner data', esc(e.message)); });
  }
  function ownerDashHtml(d) {
    var f = state.ownerFilter, t = d.totals || {};
    var label = f.period === 'lifetime' ? 'lifetime' : (f.period === 'month' ? MONTHS[f.month] + ' ' + f.year : String(f.year));
    var h = '<div class="jff-kpis">' +
      kpi('Invested (capital)', compact(t.capital), 'violet', 'across ' + (d.vehicle_count || 0) + ' car(s)') +
      kpi('Profit share', compact(t.weighted_profit), t.weighted_profit >= 0 ? 'brand' : 'bad', label) +
      kpi('Equity value', compact(t.equity_value), 'good', 'current') +
      kpi('Unwithdrawn', compact(t.unwithdrawn), 'warn', 'available to draw') +
      '</div>';
    h += '<div class="jff-bchips">' + chip('Revenue share', compact(t.weighted_revenue)) +
      chip('Entitlement (' + label + ')', compact(t.entitled)) + chip('Withdrawn (' + label + ')', compact(t.withdrawn)) +
      chip('Reserve share', compact(t.reserve)) + chip('RD share', compact(t.rd)) + '</div>';

    if (!d.vehicles || !d.vehicles.length) {
      return h + card('By vehicle', emptyState('No equity in this scope', 'This owner holds no share in the selected vehicle/period.'));
    }
    var body = '<div class="jff-xscroll"><table class="jff-tbl jff-tbl--grid"><thead><tr><th>Vehicle</th><th class="num">Share</th><th class="num">Invested</th><th class="num">Revenue</th><th class="num">Profit</th><th class="num">Equity</th><th class="num">Unwithdrawn</th></tr></thead><tbody>' +
      d.vehicles.map(function (v) {
        return '<tr><td><b>' + esc(v.vehicle_name) + '</b><div class="jff-sub">entitlement ' + money(v.entitled) + ' · withdrawn ' + money(v.withdrawn) + ' · loan ' + money(v.outstanding_loan) + '</div></td>' +
          '<td class="num"><span class="jff-pill">' + pct(v.percent) + '%</span></td>' +
          '<td class="num"><b>' + money(v.capital) + '</b></td><td class="num">' + money(v.weighted_revenue) + '</td>' +
          '<td class="num">' + money(v.weighted_profit) + '</td><td class="num">' + money(v.equity_value) + '</td>' +
          '<td class="num"><b>' + money(v.unwithdrawn) + '</b></td></tr>';
      }).join('') + '</tbody></table></div>';
    return h + card('Investment &amp; share by vehicle', body);
  }

  // ==================================================================== wiring
  function wire() {
    if (el('jff-veh')) el('jff-veh').onchange = function () { state.vehicle = parseInt(this.value, 10); state.view = 'overview'; reload(); };
    if (el('jff-prev')) el('jff-prev').onclick = function () { shift(-1); };
    if (el('jff-next')) el('jff-next').onclick = function () { shift(1); };
    document.querySelectorAll('#jff-root .jff-tab').forEach(function (b) {
      b.onclick = function () { state.view = b.getAttribute('data-pview'); render(); };
    });
    if (el('jff-add')) el('jff-add').onclick = openAddMenu;
    if (el('jff-manage')) el('jff-manage').onclick = openManageMenu;
    if (el('jff-config')) el('jff-config').onclick = formOwnership;
    if (el('jff-config2')) el('jff-config2').onclick = formOwnership;
    if (el('jff-onroad')) el('jff-onroad').onclick = formCostItems;
    if (el('jff-onroad2')) el('jff-onroad2').onclick = formCostItems;
    if (el('jff-loan')) el('jff-loan').onclick = formLoan;
    if (el('jff-loan2')) el('jff-loan2').onclick = formLoan;
    document.querySelectorAll('#jff-root [data-setup]').forEach(function (b) {
      b.onclick = function () { openSetupStep(b.getAttribute('data-setup')); };
    });
    document.querySelectorAll('#jff-root [data-recalc]').forEach(function (b) {
      b.onclick = function () {
        b.disabled = true;
        post('/finance/loans/' + b.getAttribute('data-recalc') + '/recalc', {})
          .then(function (r) { toast('Ledger recalculated \u2014 now owes ' + money(r.outstanding)); reload(); })
          .catch(function (e) { b.disabled = false; toast(e.message || 'Could not recalculate', true); });
      };
    });
    document.querySelectorAll('#jff-root [data-sched]').forEach(function (b) {
      b.onclick = function () { viewSchedule(b.getAttribute('data-sched')); };
    });
  }
  function shift(d) {
    var m = state.month + d, y = state.year;
    if (m < 1) { m = 12; y--; } if (m > 12) { m = 1; y++; }
    if (y > NOW.getFullYear() || (y === NOW.getFullYear() && m > NOW.getMonth() + 1)) return;
    state.month = m; state.year = y; reload();
  }

  // ===================================================================== modal
  function modal(title, bodyHtml, onSubmit, submitLabel, opts) {
    opts = opts || {};
    var ov = document.createElement('div'); ov.className = 'jff-ov';
    ov.innerHTML = '<div class="jff-modal' + (opts.wide ? ' jff-modal--wide' : '') + '">' +
      '<header class="jff-modal__head"><h3>' + title + '</h3><button class="jff-x" aria-label="Close">✕</button></header>' +
      '<form class="jff-modal__body">' + bodyHtml + '</form>' +
      '<footer class="jff-modal__foot"><button type="button" class="jff-btn jff-cancel">Cancel</button>' +
      (onSubmit ? '<button type="submit" class="jff-btn jff-btn--primary jff-ok">' + esc(submitLabel || 'Save') + '</button>' : '') +
      '</footer></div>';
    document.body.appendChild(ov);
    function close() { ov.remove(); }
    ov.querySelector('.jff-x').onclick = close;
    ov.querySelector('.jff-cancel').onclick = close;
    ov.addEventListener('mousedown', function (e) { if (e.target === ov) close(); });
    var form = ov.querySelector('form');
    var okBtn = ov.querySelector('.jff-ok');
    if (okBtn) okBtn.onclick = function (e) { e.preventDefault(); form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true })); };
    form.onsubmit = function (e) {
      e.preventDefault();
      if (!onSubmit) return;
      var data = {}; ov.querySelectorAll('[name]').forEach(function (f) { data[f.name] = f.value; });
      if (okBtn) { okBtn.disabled = true; okBtn.textContent = 'Saving…'; }
      Promise.resolve(onSubmit(data)).then(function (ok) {
        if (ok !== false) { close(); reload(); }
        else if (okBtn) { okBtn.disabled = false; okBtn.textContent = submitLabel || 'Save'; }
      }).catch(function (err) {
        if (okBtn) { okBtn.disabled = false; okBtn.textContent = submitLabel || 'Save'; }
        toast(err.message || 'Could not save', true);
      });
    };
    return ov;
  }
  function fld(label, name, type, value, hint) {
    return '<label class="jff-f"><span>' + esc(label) + (hint ? ' <i class="jff-hint">' + esc(hint) + '</i>' : '') + '</span>' +
      '<input class="jff-in" name="' + name + '" type="' + (type || 'text') + '"' + (type === 'number' ? ' step="0.01"' : '') +
      ' value="' + esc(value == null ? '' : value) + '"></label>';
  }
  function sel(label, name, opts, value) {
    return '<label class="jff-f"><span>' + esc(label) + '</span><select class="jff-in" name="' + name + '">' +
      opts.map(function (o) { return '<option value="' + esc(o[0]) + '"' + (String(o[0]) === String(value) ? ' selected' : '') + '>' + esc(o[1]) + '</option>'; }).join('') +
      '</select></label>';
  }
  /**
   * items: [key, title, subtitle, badge?] where badge is {text, cls}.
   * `intro` says what the menu as a whole is for and `numbered` turns it into
   * an ordered checklist — which is what makes the setup flow readable.
   */
  function menu(title, items, onPick, opts) {
    opts = opts || {};
    var body = (opts.intro ? '<p class="jff-note">' + opts.intro + '</p>' : '') +
      '<div class="jff-menu">' + items.map(function (i, n) {
        if ('--' === i[0]) { return '<div class="jff-menu__head">' + esc(i[1]) + '</div>'; }
        var badge = i[3] ? '<span class="jff-badge ' + i[3].cls + '">' + esc(i[3].text) + '</span>' : '';
        return '<button type="button" class="jff-menu__item" data-k="' + i[0] + '">' +
          '<span class="jff-menu__row">' +
          (opts.numbered ? '<span class="jff-step">' + (n + 1) + '</span>' : '') +
          '<span class="jff-menu__t">' + esc(i[1]) + '</span>' + badge + '</span>' +
          (i[2] ? '<span class="jff-menu__s">' + esc(i[2]) + '</span>' : '') + '</button>';
      }).join('') + '</div>';
    var ov = modal(title, body, null, null, opts.wide ? { wide: true } : null);
    ov.querySelectorAll('.jff-menu__item').forEach(function (b) {
      b.onclick = function () { ov.remove(); onPick(b.getAttribute('data-k')); };
    });
    return ov;
  }
  function toast(msg, err) {
    var t = document.createElement('div');
    t.className = 'jff-toast' + (err ? ' is-err' : ''); t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(function () { t.classList.add('show'); }, 10);
    setTimeout(function () { t.classList.remove('show'); setTimeout(function () { t.remove(); }, 300); }, 2600);
  }
  function ok(msg) { return function () { toast(msg); return true; }; }

  // ===================================================================== menus
  function openAddMenu() {
    // Grouped by direction, because the confusing pairs are the ones that
    // share a word but move money opposite ways: an owner putting money in
    // versus taking it out, and the vehicle's cash going into an RD.
    var items = [
      ['--', 'Running the vehicle'],
      ['expense', 'Vehicle expense', 'Money spent on the vehicle \u2014 salary, union fee, servicing, insurance, repairs'],
      ['emi', 'EMI / loan payment', 'A loan instalment. Interest and principal are split automatically'],
      ['--', 'Setting money aside'],
      ['reserve', 'Cash reserve', 'Earmark vehicle cash for a future bill \u2014 insurance, tyres, permit. The money stays with the vehicle'],
      ['rd', 'Recurring deposit (RD)', 'Move vehicle cash out into a deposit that earns interest. Not an expense \u2014 it stays an asset']
    ];
    if (CFG.caps.withdraw || CFG.caps.admin) {
      items.push(['--', 'Owner money']);
    }
    if (CFG.caps.admin) {
      items.push(['capital', 'Owner puts money IN', 'An owner adds capital to this car. Raises what they have invested']);
    }
    if (CFG.caps.withdraw) {
      items.push(['withdrawal', 'Owner takes money OUT', 'Pay an owner from the profit they have earned. Lowers their unwithdrawn balance']);
    }
    menu('Add transaction \u2014 ' + esc(MONTHS[state.month] + ' ' + state.year), items, function (k) {
      ({ expense: formExpense, emi: formEmi, reserve: formReserve, rd: formRd,
         withdrawal: formWithdrawal, capital: formCapital }[k])();
    }, { wide: true });
  }

  function openManageMenu() {
    var s = state.statement || {};
    var items = [];
    if (CFG.caps.admin) {
      items.push(['vsetup', 'Vehicle setup', 'Cost, funding and owners — in order, showing what is still missing']);
    }
    items.push(['export', 'Export report (CSV)', 'Lifetime, expenses, loans, reserves, RD, payouts']);
    if (CFG.caps.admin && state.view === 'overview') {
      items.push(s.closed ? ['reopen', 'Reopen month', 'Correct a finalised month'] : ['close', 'Close month', 'Finalise entitlements for this month']);
    }
    menu('Manage', items, function (k) {
      ({ vsetup: openSetupMenu, export: openExportMenu, close: doClose, reopen: doReopen }[k])();
    });
  }
  function openExportMenu() {
    menu('Export report', [
      ['lifetime', 'Lifetime performance', 'Month-by-month revenue, profit, cash, loan'],
      ['vehicle-expenses', 'Vehicle expenses', 'All operating expenses'],
      ['loan-ledger', 'Loan repayment ledger', 'EMI, interest, principal, balance'],
      ['reserve-statement', 'Cash reserve statement', 'Allocations, releases, spends'],
      ['rd-statement', 'RD / investment statement', 'Contributions, interest, withdrawals'],
      ['withdrawals', 'Owner withdrawals', 'Payouts by owner']
    ], function (rep) {
      api('/finance/export?report=' + rep + '&vehicle_id=' + state.vehicle).then(function (r) {
        var a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([r.csv || ''], { type: 'text/csv' }));
        a.download = r.filename || 'report.csv';
        document.body.appendChild(a); a.click(); setTimeout(function () { a.remove(); }, 100);
        toast('Downloaded ' + (r.filename || 'report.csv'));
      }).catch(function (e) { toast(e.message || 'Export failed', true); });
    });
  }

  // ===================================================================== forms
  /**
   * One form for both jobs. Passing the existing row switches it to an edit:
   * the fields start filled and it PATCHes that row instead of adding a new
   * one. The vehicle is never sent on an edit, because the server drops it.
   */
  function formExpense(row) {
    var cats = state.meta.categories.map(function (c) { return [c.name, c.name]; });
    var e = row || {};
    modal((row ? 'Edit expense — ' : 'Vehicle expense — ') + esc(vehicleName(state.vehicle)),
      sel('Category', 'category', cats, e.category || '') +
      fld('Amount', 'amount', 'number', e.amount == null ? '' : e.amount) +
      fld('Date', 'expense_date', 'date', e.expense_date || today()) +
      sel('Paid from', 'source_of_funds', [['cash', 'Vehicle cash'], ['reserve', 'Cash reserve'], ['owner', 'Owner pocket'], ['other', 'Other']], e.source_of_funds || 'cash') +
      fld('Paid to', 'paid_to', 'text', e.paid_to || '', 'optional'),
      function (d) {
        if (row) {
          return api('/finance/vehicle-expenses/' + row.id, { method: 'PATCH', body: JSON.stringify(d) }).then(ok('Expense updated'));
        }
        d.vehicle_id = state.vehicle;
        return post('/finance/vehicle-expenses', d).then(ok('Expense added'));
      }, row ? 'Save changes' : 'Add expense');
  }
  function formEmi() {
    var loans = (state.funding && state.funding.loans) || [];
    if (!loans.length) {
      toast('Add the loan first.', true);
      formLoan();
      return;
    }
    var body = '<p class="jff-note">Enter <b>what you actually paid</b>. You never type the interest \u2014 it is worked out from the balance still owed and the rate, and whatever is left over goes to principal. Paying more than the EMI just clears the loan sooner.</p>' +
      sel('Loan', 'loan_id', loans.map(function (l) {
        return [l.loan_id, (l.lender || 'Loan') + ' \u00B7 owes ' + money(l.outstanding)];
      }), loans[0].loan_id) +
      fld('Amount paid', 'emi_amount', 'number', loans[0].emi, 'scheduled EMI is ' + money(loans[0].emi)) +
      fld('Payment date', 'txn_date', 'date', today()) +
      '<div class="jff-preview" id="jff-emi-preview"></div>';

    var ov = modal('Record a loan payment', body, function (d) {
      if (!(parseFloat(d.emi_amount) > 0)) { toast('Enter the amount paid.', true); return false; }
      d.type = 'emi';
      return post('/finance/loans/' + d.loan_id + '/transactions', d).then(ok('Payment recorded'));
    }, 'Record payment');

    function render() {
      var id = parseInt(ov.querySelector('[name=loan_id]').value, 10);
      var l = loans.filter(function (x) { return x.loan_id === id; })[0];
      var paid = parseFloat(ov.querySelector('[name=emi_amount]').value || 0) || 0;
      var box = ov.querySelector('#jff-emi-preview');
      if (!l || paid <= 0) {
        box.innerHTML = '<span class="jff-hint">Enter the amount paid to see how it splits.</span>';
        return;
      }
      var interest = Math.round(l.outstanding * (l.rate / 12 / 100) * 100) / 100;
      if (interest > paid) { interest = paid; }
      var principal = Math.round((paid - interest) * 100) / 100;
      if (principal > l.outstanding) { principal = l.outstanding; }
      var after = Math.max(0, Math.round((l.outstanding - principal) * 100) / 100);
      box.innerHTML = '<div class="jff-minis">' +
        miniStat('Interest', money(interest)) + miniStat('Principal', money(principal)) +
        miniStat('Owed before', money(l.outstanding)) + miniStat('Owed after', money(after)) +
        '</div>' +
        (after <= 0 ? '<div class="jff-sub" style="margin-top:8px">This payment clears the loan.</div>' : '');
    }
    ov.querySelectorAll('.jff-in').forEach(function (i) {
      i.addEventListener('input', render);
      i.addEventListener('change', render);
    });
    render();
  }

  function formReserve() {
    if (!state.reserves.length) {
      modal('Create cash reserve', fld('Reserve name', 'name', 'text', 'General', 'e.g. Insurance, Tyres') + fld('Opening balance', 'opening_balance', 'number', '', 'optional'),
        function (d) { return post('/finance/vehicles/' + state.vehicle + '/reserves', d).then(ok('Reserve created')); }, 'Create reserve');
      return;
    }
    modal('Cash reserve', '<p class="jff-note">A reserve <b>earmarks cash the vehicle already has</b> for a bill that is coming — insurance, tyres, a permit renewal. Allocating is not an expense; it only holds the money back from the owners until it is spent.</p>' +
      sel('Reserve', 'reserve_id', state.reserves.map(function (r) { return [r.id, r.name + ' · ' + money(r.balance)]; }), state.reserves[0].id) +
      sel('Action', 'type', [['allocate', 'Allocate — set cash aside'], ['release', 'Release — back to cash'], ['spend', 'Spend — pay from reserve']], 'allocate') +
      fld('Amount', 'amount', 'number') + fld('Date', 'txn_date', 'date', today()),
      function (d) { return post('/finance/reserves/' + d.reserve_id + '/movements', d).then(ok('Reserve updated')); }, 'Save');
  }
  function formRd() {
    if (!state.rds.length) {
      modal('Create RD / investment', fld('RD name', 'name') + sel('Shared across vehicles', 'is_shared', [['0', 'No — this car only'], ['1', 'Yes — shared']], '0'),
        function (d) { return post('/finance/rd', d).then(ok('RD created')); }, 'Create RD');
      return;
    }
    modal('Recurring deposit (RD)', '<p class="jff-note">An RD moves the vehicle’s cash <b>out into a deposit that earns interest</b>. It is not an expense — the money is still an asset, it has just changed form. This is the vehicle investing, not an owner.</p>' +
      sel('RD account', 'rd_id', state.rds.map(function (r) { return [r.id, r.name + (r.is_shared == 1 ? ' (shared)' : '')]; }), state.rds[0].id) +
      sel('Type', 'type', [['contribution', 'Contribution — cash goes into the RD'], ['withdrawal', 'Withdrawal — cash comes back out'], ['interest', 'Interest credited — the RD earned interest']], 'contribution') +
      fld('Amount', 'amount', 'number') + fld('Date', 'txn_date', 'date', today()),
      function (d) { d.vehicle_id = state.vehicle; return post('/finance/rd/' + d.rd_id + '/transactions', d).then(ok('RD updated')); }, 'Save');
  }
  function ownerOpts() { return state.meta.owners.map(function (o) { return [o.id, o.name]; }); }
  function formWithdrawal() {
    if (!state.meta.owners.length) { toast('Add owners first (Manage → Ownership).', true); return; }
    modal('Owner takes money out', '<p class="jff-note"><b>Money going OUT</b> to an owner, from the profit they have already earned on closed months. It is capped at their unwithdrawn balance — record it as an advance to go beyond that.</p>' +
      sel('Owner', 'owner_id', ownerOpts(), '') + fld('Amount', 'amount', 'number') +
      sel('Type', 'type', [['withdrawal', 'Withdrawal — from entitlement'], ['advance', 'Advance — beyond entitlement']], 'withdrawal') +
      fld('Date', 'txn_date', 'date', today()),
      function (d) { return post('/finance/vehicles/' + state.vehicle + '/withdrawals', d).then(ok('Withdrawal recorded')); }, 'Record');
  }
  function formCapital() {
    if (!state.meta.owners.length) { toast('Add owners first (Manage → Ownership).', true); return; }
    modal('Owner puts money in — ' + esc(vehicleName(state.vehicle)),
      '<p class="jff-note"><b>Money coming IN</b> from an owner’s pocket into this car. It raises what that owner has invested here. It does not change their share % — that is set under who owns it.</p>' +
      sel('Owner', 'owner_id', ownerOpts(), '') + fld('Investment amount', 'amount', 'number') +
      fld('Investment date', 'txn_date', 'date', today(), 'can differ per owner') +
      sel('Type', 'type', [['capital', 'Capital — equity investment'], ['advance', 'Advance — repayable']], 'capital'),
      function (d) { return post('/finance/vehicles/' + state.vehicle + '/capital', d).then(ok('Investment recorded')); }, 'Record investment');
  }
  function formSetup() {
    var f = (state.summary && state.summary.finance) || {};
    modal('Opening balances — ' + esc(vehicleName(state.vehicle)),
      '<p class="jff-note">Only needed when this vehicle was already running before you started tracking it here. The purchase price comes from <b>what the vehicle cost</b>, and owner money from <b>who owns it</b> — not from this screen.</p>' +
      '<div class="jff-two">' +
      fld('Purchase date', 'purchase_date', 'date', f.purchase_date) +
      fld('Estimated value today', 'estimated_value', 'number', f.estimated_value) +
      fld('Opening cash', 'opening_cash', 'number', f.opening_cash) +
      fld('Opening reserve', 'opening_reserve', 'number', f.opening_reserve) +
      fld('Opening outstanding loan', 'opening_outstanding_loan', 'number', f.opening_outstanding_loan) +
      fld('Financial opening date', 'financial_opening_date', 'date', f.financial_opening_date, 'tracking starts here') +
      '</div>',
      function (d) { return post('/finance/vehicles/' + state.vehicle + '/setup', d).then(ok('Setup saved')); }, 'Save setup');
  }

  // ============================== Ownership & investment configuration (§4) ===
  function formOwnership() {
    api('/finance/vehicles/' + state.vehicle + '/capital').then(function (caps) {
      var inv = {};
      (caps || []).forEach(function (c) {
        if (c.is_voided == 1 || c.type === 'adjustment') return;
        inv[c.owner_id] = (inv[c.owner_id] || 0) + Number(c.amount);
      });
      ownershipModal(inv);
    }).catch(function () { ownershipModal({}); });
  }

  function ownershipModal(invested) {
    var owners = state.meta.owners || [];
    var eq = {}; ((state.summary && state.summary.equity) || []).forEach(function (e) { eq[e.owner_id] = Number(e.percent); });

    var intro = '<p class="jff-note">Give each owner a <b>share %</b> of this car (must total 100%), and record what they <b>invested</b>. ' +
      'Each investment carries its own date, so owners can put money in at different times.</p>';

    var add = '<div class="jff-addrow"><input class="jff-in" id="jff-newowner" placeholder="New owner name" autocomplete="off">' +
      '<button type="button" class="jff-btn" id="jff-addowner">Add owner</button></div>';

    var table = '';
    if (!owners.length) {
      table = emptyState('No owners yet', 'Add the first owner above to start the share split.');
    } else {
      table = '<table class="jff-tbl jff-tbl--form"><thead><tr><th>Owner</th><th class="num">Share %</th><th class="num">Invested</th><th>Add investment</th></tr></thead><tbody>' +
        owners.map(function (o) {
          return '<tr><td><b>' + esc(o.name) + '</b></td>' +
            '<td class="num"><input class="jff-in jff-in--xs jff-pctin" name="pct_' + o.id + '" type="number" step="0.01" value="' + (eq[o.id] != null ? pct(eq[o.id]) : '') + '" placeholder="0"></td>' +
            '<td class="num jff-invcell">' + money(invested[o.id] || 0) + '</td>' +
            '<td><div class="jff-inv"><input class="jff-in jff-in--sm" name="inv_' + o.id + '" type="number" step="0.01" placeholder="amount ' + CUR + '">' +
            '<input class="jff-in jff-in--sm" name="invd_' + o.id + '" type="date" value="' + today() + '"></div></td></tr>';
        }).join('') +
        '</tbody></table>' +
        '<div class="jff-totalrow">Total share <b id="jff-pcttotal">0%</b></div>';
    }

    var eff = fld('Share effective from', 'effective_from', 'date', state.year + '-' + String(state.month).padStart(2, '0') + '-01',
      'applies to the share split; closed months stay unchanged');

    var ov = modal('Ownership &amp; investment — ' + esc(vehicleName(state.vehicle)),
      intro + add + table + eff, function (d) {
        var allocations = [], invPosts = [];
        owners.forEach(function (o) {
          var p = parseFloat(d['pct_' + o.id] || 0);
          if (p > 0) allocations.push({ owner_id: o.id, percent: p });
          var amt = parseFloat(d['inv_' + o.id] || 0);
          if (amt > 0) {
            invPosts.push(post('/finance/vehicles/' + state.vehicle + '/capital', {
              owner_id: o.id, amount: amt, txn_date: d['invd_' + o.id] || d.effective_from, type: 'capital'
            }));
          }
        });
        var total = allocations.reduce(function (s, a) { return s + a.percent; }, 0);
        if (!allocations.length) { toast('Give at least one owner a share %.', true); return false; }
        if (Math.abs(total - 100) > 0.01) { toast('Share must total 100% (now ' + pct(total) + '%).', true); return false; }
        return post('/finance/vehicles/' + state.vehicle + '/equity', { allocations: allocations, effective_from: d.effective_from })
          .then(function () { return Promise.all(invPosts); })
          .then(ok(invPosts.length ? 'Ownership & investment saved' : 'Ownership saved'));
      }, 'Save', { wide: true });

    // live share total
    function recalc() {
      var t = 0;
      ov.querySelectorAll('.jff-pctin').forEach(function (i) { t += parseFloat(i.value || 0) || 0; });
      var out = ov.querySelector('#jff-pcttotal');
      if (out) { out.textContent = pct(t) + '%'; out.className = Math.abs(t - 100) < 0.01 ? 'is-ok' : 'is-bad'; }
    }
    ov.querySelectorAll('.jff-pctin').forEach(function (i) { i.addEventListener('input', recalc); });
    recalc();

    var addBtn = ov.querySelector('#jff-addowner');
    if (addBtn) addBtn.onclick = function () {
      var input = ov.querySelector('#jff-newowner');
      var name = (input.value || '').trim();
      if (!name) { input.focus(); return; }
      addBtn.disabled = true;
      post('/finance/owners', { name: name }).then(function () {
        return loadMeta();
      }).then(function () { ov.remove(); ownershipModal(invested); })
        .catch(function (e) { addBtn.disabled = false; toast(e.message || 'Could not add owner', true); });
    };
  }

  // ================================================ vehicle setup flow ===
  /**
   * The four setup questions, in the order they depend on each other:
   * what it cost -> how it was paid for -> who owns it -> (optional) the
   * balances it started from. Each one reports whether it is answered yet,
   * so the same list drives both the menu and the overview checklist.
   */
  function setupSteps() {
    var f = state.funding || {}, sum = state.summary || {};
    var fin = sum.finance || {};
    var eq = sum.equity || [];
    var pctTotal = eq.reduce(function (s, e) { return s + Number(e.percent); }, 0);
    var onRoad = Number(f.on_road_price || 0);
    var loans = f.loans || [];
    var gap = Number(f.gap || 0);
    var balanced = onRoad > 0 && Math.abs(gap) <= 1;

    return [
      {
        key: 'onroad',
        title: 'What the vehicle cost',
        desc: 'The on-road price, line by line \u2014 vehicle cost, TCS, RTO, permit, insurance, accessories. Everything else is measured against this.',
        done: onRoad > 0,
        badge: onRoad > 0 ? { text: compact(onRoad), cls: 'is-done' } : { text: 'Not set', cls: 'is-todo' }
      },
      {
        key: 'loan',
        title: 'How it was paid for',
        desc: 'The loan \u2014 amount, rate, tenure and monthly EMI. Whatever the loan does not cover is the owners\u2019 down payment.',
        done: loans.length > 0 || balanced,
        badge: loans.length
          ? ( balanced
              ? { text: compact(f.loan_financed) + ' financed', cls: 'is-done' }
              : { text: compact(Math.abs(gap)) + ' unaccounted', cls: 'is-warn' } )
          : ( balanced ? { text: 'No loan \u2014 fully owner funded', cls: 'is-done' } : { text: 'Not set', cls: 'is-todo' } )
      },
      {
        key: 'ownership',
        title: 'Who owns it, and who put money in',
        desc: 'Each owner\u2019s share % (must total 100) and the cash they actually put into this car, each with its own date.',
        done: Math.abs(pctTotal - 100) < 0.01,
        badge: eq.length
          ? ( Math.abs(pctTotal - 100) < 0.01
              ? { text: '100% split', cls: 'is-done' }
              : { text: pct(pctTotal) + '% \u2014 must be 100', cls: 'is-warn' } )
          : { text: 'No owners', cls: 'is-todo' }
      },
      {
        key: 'setup',
        title: 'Opening balances',
        optional: true,
        desc: 'Only if this vehicle was already running before you started tracking it here \u2014 the cash, reserve and loan balance you started from.',
        done: !!fin.financial_opening_date,
        badge: fin.financial_opening_date
          ? { text: 'From ' + fmtDate(fin.financial_opening_date), cls: 'is-done' }
          : { text: 'Optional', cls: 'is-opt' }
      }
    ];
  }

  function openSetupStep(key) {
    ({ onroad: formCostItems, loan: formLoan, ownership: formOwnership, setup: formSetup }[key])();
  }

  function openSetupMenu() {
    var steps = setupSteps();
    menu('Vehicle setup \u2014 ' + esc(vehicleName(state.vehicle)),
      steps.map(function (s) { return [s.key, s.title, s.desc, s.badge]; }),
      openSetupStep,
      {
        numbered: true, wide: true,
        intro: 'Four questions, answered once per vehicle. Each one builds on the one above it \u2014 the cost comes first, because the funding and the owner shares are both measured against it.'
      });
  }

  /** Shown on the overview only while a required step is still unanswered. */
  function setupCard() {
    if (!CFG.caps.admin) return '';
    var steps = setupSteps().filter(function (s) { return !s.optional; });
    var todo = steps.filter(function (s) { return !s.done; });
    if (!todo.length) return '';
    var body = '<div class="jff-menu">' + steps.map(function (s, n) {
      return '<button type="button" class="jff-menu__item" data-setup="' + s.key + '">' +
        '<span class="jff-menu__row">' +
        '<span class="jff-step' + (s.done ? ' is-done' : '') + '">' + (s.done ? '\u2713' : (n + 1)) + '</span>' +
        '<span class="jff-menu__t">' + esc(s.title) + '</span>' +
        '<span class="jff-badge ' + s.badge.cls + '">' + esc(s.badge.text) + '</span></span>' +
        '<span class="jff-menu__s">' + esc(s.desc) + '</span></button>';
    }).join('') + '</div>';
    return card('Finish setting up this vehicle <span class="jff-hint">' +
      todo.length + ' of ' + steps.length + ' still to answer</span>', body);
  }

  // ======================================== §3 purchase, funding & loans ===
  function meter(value, total, cls) {
    var w = total > 0 ? Math.max(0, Math.min(100, value / total * 100)) : 0;
    return '<div class="jff-meter"><i class="' + cls + '" style="width:' + w.toFixed(1) + '%"></i></div>';
  }
  function miniStat(label, value) {
    return '<div class="jff-mini"><span>' + esc(label) + '</span><b>' + value + '</b></div>';
  }

  /** On-road price, how it was funded, and whether the two reconcile. */
  function fundingCard() {
    var f = state.funding;
    var action = CFG.caps.admin ? '<button class="jff-btn jff-btn--sm" id="jff-onroad">Edit breakup</button>' : '';
    if (!f || (!f.has_breakup && !f.on_road_price)) {
      return card('Purchase &amp; funding',
        emptyState('On-road price not entered',
          'Add the breakup — vehicle cost, TCS, RTO, permit, insurance, accessories and the rest — so ROI, equity and owner shares sit on the real number.',
          CFG.caps.admin ? '<button class="jff-btn jff-btn--primary" id="jff-onroad2">Add on-road breakup</button>' : ''),
        action);
    }

    var body = '';
    var items = f.cost_items || [];
    if (items.length) {
      body += '<table class="jff-tbl"><tbody>' + items.map(function (it) {
        return '<tr><td>' + esc(it.label) + '</td><td class="num">' + money(it.amount) + '</td></tr>';
      }).join('') +
        '<tr class="is-total"><td>On-road price</td><td class="num">' + money(f.on_road_price) + '</td></tr></tbody></table>';
    } else {
      body += rows([['On-road price <span class="jff-hint">no breakup entered</span>', money(f.on_road_price), true]]);
    }

    body += '<div class="jff-fund">' +
      '<div class="jff-fund__row"><span>Loan financed</span><b>' + money(f.loan_financed) + '</b></div>' +
      meter(f.loan_financed, f.on_road_price, 'is-loan') +
      '<div class="jff-fund__row"><span>Owner capital</span><b>' + money(f.owner_capital) + '</b></div>' +
      meter(f.owner_capital, f.on_road_price, 'is-cap') +
      '</div>';

    var gap = Number(f.gap || 0);
    var gapLabel = gap > 0.5
      ? '<span class="jff-warn">Not yet funded</span>'
      : (gap < -0.5 ? '<span class="jff-warn">Funded above on-road price</span>' : '<span class="jff-good">Fully funded</span>');
    body += rows([
      ['Down payment <span class="jff-hint">on-road − loan</span>', money(f.down_payment)],
      [gapLabel, money(Math.abs(gap)), true]
    ]);

    return card('Purchase &amp; funding <span class="jff-hint">what it cost and who paid</span>', body, action);
  }

  /** Loan terms, EMI progress and a way into the amortisation schedule. */
  function loansCard() {
    var f = state.funding, loans = (f && f.loans) || [];
    var action = CFG.caps.admin ? '<button class="jff-btn jff-btn--sm" id="jff-loan">Add / edit loan</button>' : '';
    if (!loans.length) {
      return card('Loan &amp; EMI',
        emptyState('No loan on this vehicle',
          'Add the loan to track monthly EMIs, the interest/principal split and the outstanding balance.',
          CFG.caps.admin ? '<button class="jff-btn jff-btn--primary" id="jff-loan2">Add loan</button>' : ''),
        action);
    }
    var body = loans.map(function (l) {
      var n = Number(l.tenure_months) || 0;
      return '<div class="jff-loan">' +
        '<div class="jff-loan__top">' +
        '<div><b>' + esc(l.lender || 'Loan') + '</b>' + (l.status === 'closed' ? ' <span class="jff-hint">closed</span>' : '') +
        '<div class="jff-sub">' + money(l.amount) + ' at ' + pct(l.rate) + '% p.a.' + (n ? ' for ' + n + ' months' : '') +
        (l.start_date ? ' · from ' + fmtDate(l.start_date) : '') + '</div></div>' +
        '<div class="jff-loan__acts">' +
        (CFG.caps.admin ? '<button class="jff-btn jff-btn--sm" data-recalc="' + l.loan_id + '" title="Replay every payment from the loan terms">Recalculate</button>' : '') +
        '<button class="jff-btn jff-btn--sm" data-sched="' + l.loan_id + '">EMI schedule</button></div></div>' +
        meter(l.emis_paid, n, 'is-loan') +
        '<div class="jff-minis">' +
        miniStat('Monthly EMI', money(l.emi)) +
        miniStat('EMIs paid', l.emis_paid + (n ? ' / ' + n : '')) +
        miniStat('Outstanding', money(l.outstanding)) +
        miniStat('Total interest', money(l.total_interest)) +
        '</div></div>';
    }).join('');
    return card('Loan &amp; EMI <span class="jff-hint">monthly repayment plan</span>', body, action);
  }

  // ---------------------------------------- on-road breakup (dynamic rows)
  function formCostItems() {
    api('/finance/vehicles/' + state.vehicle + '/cost-items').then(function (d) {
      var items = (d.items || []).map(function (i) { return { label: i.label, amount: Number(i.amount) }; });
      if (!items.length) {
        items = (d.default_labels || []).map(function (l) { return { label: l, amount: '' }; });
      }
      costModal(items);
    }).catch(function (e) { toast(e.message || 'Could not load the breakup', true); });
  }

  function costModal(items) {
    function rowHtml(it) {
      return '<tr><td><input class="jff-in jff-in--sm jff-ci-l" value="' + esc(it.label) + '" placeholder="Line item"></td>' +
        '<td class="num"><input class="jff-in jff-in--sm jff-ci-a" type="number" step="0.01" value="' +
        (it.amount === '' || it.amount == null ? '' : it.amount) + '" placeholder="0.00"></td>' +
        '<td class="jff-ci-x"><button type="button" class="jff-x jff-ci-del" title="Remove row">✕</button></td></tr>';
    }
    var body = '<p class="jff-note">Every line that made up the on-road price. Add or remove rows freely — the total below is what this vehicle is treated as costing, and it drives ROI, equity and owner shares.</p>' +
      '<table class="jff-tbl jff-tbl--form"><thead><tr><th>Line item</th><th class="num">Amount</th><th></th></tr></thead>' +
      '<tbody id="jff-ci-body">' + items.map(rowHtml).join('') + '</tbody></table>' +
      '<div class="jff-addrow"><button type="button" class="jff-btn" id="jff-ci-add">+ Add row</button>' +
      '<div class="jff-totalrow" style="flex:1">On-road price <b id="jff-ci-total">—</b></div></div>';

    var ov = modal('On-road price breakup — ' + esc(vehicleName(state.vehicle)), body, function () {
      var out = collect();
      if (!out.length) { toast('Add at least one line item with an amount.', true); return false; }
      return post('/finance/vehicles/' + state.vehicle + '/cost-items', { items: out }).then(ok('On-road breakup saved'));
    }, 'Save breakup', { wide: true });

    function collect() {
      var out = [];
      ov.querySelectorAll('#jff-ci-body tr').forEach(function (tr) {
        var label = (tr.querySelector('.jff-ci-l').value || '').trim();
        var amt = parseFloat(tr.querySelector('.jff-ci-a').value || 0) || 0;
        if (label) out.push({ label: label, amount: amt });
      });
      return out;
    }
    function recalc() {
      var t = 0;
      ov.querySelectorAll('.jff-ci-a').forEach(function (i) { t += parseFloat(i.value || 0) || 0; });
      ov.querySelector('#jff-ci-total').textContent = money(t);
    }
    function wireRows() {
      ov.querySelectorAll('.jff-ci-del').forEach(function (b) {
        b.onclick = function () { b.closest('tr').remove(); recalc(); };
      });
      ov.querySelectorAll('.jff-ci-a').forEach(function (i) { i.oninput = recalc; });
    }
    ov.querySelector('#jff-ci-add').onclick = function () {
      var tb = ov.querySelector('#jff-ci-body');
      tb.insertAdjacentHTML('beforeend', rowHtml({ label: '', amount: '' }));
      wireRows();
      tb.lastElementChild.querySelector('.jff-ci-l').focus();
    };
    wireRows();
    recalc();
  }

  // ------------------------------------------------- loan terms & EMI plan
  function formLoan() {
    var loans = (state.funding && state.funding.loans) || [];
    if (!loans.length) { loanModal(null); return; }
    var items = loans.map(function (l) {
      return ['id:' + l.loan_id, l.lender || 'Loan', money(l.amount) + ' · EMI ' + money(l.emi)];
    });
    items.push(['new', 'Add another loan', 'A second lender on this vehicle']);
    menu('Loan & EMI', items, function (k) {
      if (k === 'new') { loanModal(null); return; }
      var id = parseInt(k.slice(3), 10);
      loanModal(loans.filter(function (l) { return l.loan_id === id; })[0]);
    });
  }

  function loanModal(loan) {
    var f = state.funding || {};
    var suggested = Math.max(0, Number(f.on_road_price || 0) - Number(f.owner_capital || 0));
    var body = '<p class="jff-note">The EMI is worked out on a reducing balance. Leave the EMI blank and it is calculated from the tenure — or leave the tenure blank and it is worked out from the EMI.</p>' +
      fld('Lender', 'lender', 'text', loan ? loan.lender : '') +
      '<div class="jff-two">' +
      fld('Loan amount', 'original_amount', 'number', loan ? loan.amount : (suggested || ''), 'financed from the on-road price') +
      fld('Interest rate', 'annual_interest_rate', 'number', loan ? loan.rate : '', '% per year') +
      fld('Tenure', 'tenure_months', 'number', loan ? (loan.tenure_months || '') : '', 'months') +
      fld('Monthly EMI', 'emi_amount', 'number', loan ? loan.emi : '', 'blank = calculate') +
      fld('Loan start date', 'loan_start_date', 'date', loan ? loan.start_date : today()) +
      fld('EMI due day', 'emi_due_day', 'number', loan ? (loan.emi_due_day || 5) : 5, 'day of month') +
      '</div>' +
      '<div class="jff-preview" id="jff-loan-preview"></div>';

    var ov = modal((loan ? 'Edit loan' : 'Add loan') + ' — ' + esc(vehicleName(state.vehicle)), body, function (d) {
      var amount = parseFloat(d.original_amount || 0) || 0;
      if (amount <= 0) { toast('Enter the loan amount.', true); return false; }
      var calc = preview();
      d.emi_amount = calc.emi;
      d.tenure_months = calc.months;
      var url = loan
        ? '/finance/loans/' + loan.loan_id
        : '/finance/vehicles/' + state.vehicle + '/loans';
      var req = loan
        ? api(url, { method: 'PUT', body: JSON.stringify(d) })
        : post(url, d);
      // A saved plan is only useful with its schedule built.
      return req.then(function (res) {
        var id = loan ? loan.loan_id : (res && res.id);
        return id ? post('/finance/loans/' + id + '/schedule', {}).catch(function () {}) : null;
      }).then(ok('Loan saved'));
    }, 'Save loan');

    function num(name) { return parseFloat((ov.querySelector('[name=' + name + ']') || {}).value || 0) || 0; }
    function preview() {
      var p = num('original_amount'), rate = num('annual_interest_rate');
      var months = Math.round(num('tenure_months')), emi = num('emi_amount');
      var r = rate / 12 / 100;
      if (p > 0 && months > 0 && !emi) {
        emi = r <= 0 ? p / months : p * r * Math.pow(1 + r, months) / (Math.pow(1 + r, months) - 1);
        emi = Math.round(emi * 100) / 100;
      } else if (p > 0 && emi > 0 && !months) {
        months = r <= 0 ? Math.ceil(p / emi) : (emi <= p * r ? 0 : Math.ceil(-Math.log(1 - (p * r / emi)) / Math.log(1 + r)));
      }
      return { emi: emi, months: months, principal: p };
    }
    function render() {
      var c = preview(), box = ov.querySelector('#jff-loan-preview');
      if (!c.principal || !c.emi || !c.months) {
        box.innerHTML = '<span class="jff-hint">Enter the amount, rate and either a tenure or an EMI.</span>';
        return;
      }
      var payable = c.emi * c.months, interest = payable - c.principal;
      box.innerHTML = '<div class="jff-minis">' +
        miniStat('Monthly EMI', money(c.emi)) + miniStat('Tenure', c.months + ' months') +
        miniStat('Total payable', money(payable)) + miniStat('Total interest', money(interest)) +
        '</div>';
    }
    ov.querySelectorAll('.jff-in').forEach(function (i) { i.addEventListener('input', render); });
    render();
  }

  // ------------------------------------------------- EMI amortisation plan
  function viewSchedule(loanId) {
    api('/finance/loans/' + loanId + '/schedule').then(function (list) {
      if (!list || !list.length) {
        modal('EMI schedule', '<p class="jff-note">No schedule built for this loan yet. Building it lays out every instalment with its interest and principal split.</p>',
          function () { return post('/finance/loans/' + loanId + '/schedule', {}).then(ok('Schedule built')); }, 'Build schedule');
        return;
      }
      var paid = list.filter(function (s) { return s.status === 'paid'; }).length;
      var body = '<div class="jff-minis">' +
        miniStat('Instalments', String(list.length)) + miniStat('Paid', String(paid)) +
        miniStat('Remaining', String(list.length - paid)) +
        miniStat('Total interest', money(list.reduce(function (s, x) { return s + Number(x.interest_portion); }, 0))) +
        '</div>' +
        '<div class="jff-scroll"><table class="jff-tbl jff-tbl--grid"><thead><tr><th>#</th><th>Due</th>' +
        '<th class="num">EMI</th><th class="num">Interest</th><th class="num">Principal</th><th class="num">Balance</th></tr></thead><tbody>' +
        list.map(function (s) {
          return '<tr' + (s.status === 'paid' ? ' class="is-paid"' : '') + '><td>' + s.installment_no + '</td>' +
            '<td class="jff-date">' + fmtDate(s.due_date) + '</td>' +
            '<td class="num">' + money(s.emi_amount) + '</td><td class="num">' + money(s.interest_portion) + '</td>' +
            '<td class="num">' + money(s.principal_portion) + '</td><td class="num">' + money(s.closing_balance) + '</td></tr>';
        }).join('') + '</tbody></table></div>';
      var ov = modal('EMI schedule', body, null, null, { wide: true });
      if (CFG.caps.admin) {
        var foot = ov.querySelector('.jff-modal__foot');
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'jff-btn'; b.textContent = 'Rebuild from loan terms';
        b.onclick = function () {
          b.disabled = true;
          post('/finance/loans/' + loanId + '/schedule', {}).then(function () { ov.remove(); toast('Schedule rebuilt'); viewSchedule(loanId); })
            .catch(function (e) { b.disabled = false; toast(e.message || 'Could not rebuild', true); });
        };
        foot.insertBefore(b, foot.firstChild);
      }
    }).catch(function (e) { toast(e.message || 'Could not load the schedule', true); });
  }

  // ------------------------------- §14 owner x vehicle investment matrix
  function loadMatrix() {
    var wrap = el('jff-matrix');
    if (!wrap) return;
    api('/finance/investment-matrix').then(function (m) {
      state.matrix = m;
      wrap.innerHTML = matrixHtml(m);
    }).catch(function (e) { wrap.innerHTML = emptyState('Could not load the matrix', esc(e.message)); });
  }
  function matrixHtml(m) {
    var vs = m.vehicles || [], os = m.owners || [];
    if (!vs.length || !os.length) {
      return card('Who invested in which car', emptyState('Nothing to map yet', 'Add owners and their investment on each car first.'));
    }
    var head = '<tr><th>Owner</th>' + vs.map(function (v) {
      return '<th class="num">' + esc(v.vehicle_name) + '<div class="jff-sub">on-road ' + compact(v.on_road) + '</div></th>';
    }).join('') + '<th class="num">Total</th></tr>';
    var body = os.map(function (o) {
      return '<tr><td><b>' + esc(o.name) + '</b></td>' + o.cells.map(function (c) {
        if (!c.capital && !c.percent) return '<td class="num jff-nil">—</td>';
        return '<td class="num"><b>' + money(c.capital) + '</b>' +
          (c.percent ? '<div class="jff-sub">' + pct(c.percent) + '% share</div>' : '<div class="jff-sub">no share</div>') + '</td>';
      }).join('') + '<td class="num"><b>' + money(o.total) + '</b></td></tr>';
    }).join('');
    var foot = '<tr class="is-total"><td>Invested per car</td>' + vs.map(function (v) {
      return '<td class="num">' + money(v.capital) + '</td>';
    }).join('') + '<td class="num">' + money(m.total) + '</td></tr>';
    return card('Who invested in which car <span class="jff-hint">every owner against every vehicle</span>',
      '<div class="jff-scroll"><table class="jff-tbl jff-tbl--grid"><thead>' + head + '</thead><tbody>' + body + foot + '</tbody></table></div>');
  }

  // ============================================================ close / reopen
  function doClose() {
    modal('Close ' + MONTHS[state.month] + ' ' + state.year,
      '<p class="jff-note">Closing snapshots this month’s revenue, cash, reserves, RD and each owner’s entitlement. ' +
      'You can reopen later with a reason if something needs correcting.</p>',
      function () { return post('/finance/vehicles/' + state.vehicle + '/close', { year: state.year, month: state.month }).then(ok('Month closed')); },
      'Close month');
  }
  function doReopen() {
    modal('Reopen ' + MONTHS[state.month] + ' ' + state.year,
      fld('Reason', 'reason', 'text', '', 'kept in the audit trail'),
      function (d) {
        if (!d.reason || !d.reason.trim()) { toast('A reason is required.', true); return false; }
        return post('/finance/vehicles/' + state.vehicle + '/reopen', { year: state.year, month: state.month, reason: d.reason }).then(ok('Month reopened'));
      }, 'Reopen month');
  }

  // ====================================================================== boot
  function boot() {
    if (!document.querySelector('.jtbfe-nav')) { return; }
    injectNav();
    // Arriving from the Vehicle Finance item in the wp-admin Fleet menu.
    if ('#finance' === location.hash) {
      setTimeout(function () {
        var a = el('jtbfe-nav-finance');
        if (a) { a.click(); }
      }, 120);
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
