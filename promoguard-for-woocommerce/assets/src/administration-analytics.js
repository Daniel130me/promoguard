/** PromoGuard business reporting workspace. */
( function () {
	'use strict';

	const config = window.PromoGuardAdmin;
	const root = config ? document.getElementById( config.rootId ) : null;
	if ( ! root || ! window.wp?.i18n ) return;

	const { __, _n, sprintf } = window.wp.i18n;
	const byId = ( id ) => document.getElementById( id );
	const REQUEST_TIMEOUT_MS = 20000;
	const RETRYABLE_STATUSES = new Set( [ 502, 503, 504 ] );
	const state = {
		activeTab: 'overview',
		loaded: new Set(),
		loading: new Set(),
		campaigns: { page: 1, confirmedPage: 1, pages: 1, perPage: 20 },
		customers: { page: 1, confirmedPage: 1, hasNext: false, perPage: 25 },
		activity: { cursor: null, items: [] },
	};

	class ReportRequestError extends Error {
		constructor( message, requestId = '' ) {
			super( message );
			this.requestId = requestId;
		}
	}

	function buildRequestUrl( path ) {
		const url = new URL( config.restUrl, window.location.origin );
		const [ routePath, queryString = '' ] = path.split( '?' );
		const restRoute = url.searchParams.get( 'rest_route' );
		if ( null !== restRoute ) {
			url.searchParams.set( 'rest_route', `${ restRoute.replace( /\/$/, '' ) }${ routePath }` );
		} else {
			url.pathname = `${ url.pathname.replace( /\/$/, '' ) }${ routePath }`;
		}
		new URLSearchParams( queryString ).forEach( ( value, key ) => url.searchParams.set( key, value ) );
		return url.toString();
	}

	async function request( path, retry = true ) {
		const controller = new AbortController();
		const timeout = window.setTimeout( () => controller.abort(), REQUEST_TIMEOUT_MS );
		try {
			const response = await window.fetch( buildRequestUrl( path ), {
				credentials: 'same-origin',
				headers: { Accept: 'application/json', 'X-WP-Nonce': config.nonce },
				signal: controller.signal,
			} );
			const text = await response.text();
			let data = null;
			try {
				data = text ? JSON.parse( text ) : null;
			} catch ( error ) {
				throw new ReportRequestError( __( 'The server returned an unreadable response. Please try again.', 'promoguard-for-woocommerce' ) );
			}
			if ( retry && RETRYABLE_STATUSES.has( response.status ) ) return request( path, false );
			if ( ! response.ok ) {
				throw new ReportRequestError(
					data?.message || __( 'PromoGuard could not load this report.', 'promoguard-for-woocommerce' ),
					data?.data?.request_id || ''
				);
			}
			return data;
		} catch ( error ) {
			if ( retry && ( 'AbortError' === error.name || error instanceof TypeError ) ) return request( path, false );
			if ( 'AbortError' === error.name ) {
				throw new ReportRequestError( __( 'The report request timed out. Try a shorter date range or try again.', 'promoguard-for-woocommerce' ) );
			}
			if ( error instanceof TypeError ) {
				throw new ReportRequestError( __( 'PromoGuard could not reach the server. Check your connection and try again.', 'promoguard-for-woocommerce' ) );
			}
			throw error;
		} finally {
			window.clearTimeout( timeout );
		}
	}

	function filterParameters() {
		const parameters = new URLSearchParams();
		new window.FormData( byId( 'promoguard-analytics-filters' ) ).forEach( ( value, key ) => {
			const normalized = String( value ).trim();
			if ( ! normalized ) return;
			if ( 'starts_at_gmt' === key || 'ends_at_gmt' === key ) {
				parameters.set( key, new Date( `${ normalized }Z` ).toISOString() );
			} else {
				parameters.set( key, 'currency' === key ? normalized.toUpperCase() : normalized );
			}
		} );
		return parameters;
	}

	function reportPath( route, extra = {}, allowed = null ) {
		const parameters = filterParameters();
		if ( allowed ) {
			[ ...parameters.keys() ].forEach( ( key ) => {
				if ( ! allowed.has( key ) ) parameters.delete( key );
			} );
		}
		Object.entries( extra ).forEach( ( [ key, value ] ) => {
			if ( null !== value && '' !== value ) parameters.set( key, String( value ) );
		} );
		const query = parameters.toString();
		return `${ route }${ query ? `?${ query }` : '' }`;
	}

	function showError( error ) {
		const notice = byId( 'promoguard-analytics-error' );
		const suffix = error.requestId ? sprintf( __( ' Request ID: %s', 'promoguard-for-woocommerce' ), error.requestId ) : '';
		notice.querySelector( 'p' ).textContent = `${ error.message }${ suffix }`;
		notice.hidden = false;
	}

	function clearError() {
		byId( 'promoguard-analytics-error' ).hidden = true;
	}

	function formatMoney( amount, currency ) {
		const numeric = Number( amount );
		if ( ! Number.isFinite( numeric ) || ! currency ) return `${ currency || '' } ${ amount ?? '—' }`.trim();
		try {
			return new Intl.NumberFormat( undefined, { style: 'currency', currency, currencyDisplay: 'code' } ).format( numeric );
		} catch ( error ) {
			return `${ currency } ${ amount }`;
		}
	}

	function formatCount( value ) {
		return new Intl.NumberFormat().format( Number( value ) || 0 );
	}

	function formatDate( value, includeTime = true ) {
		if ( ! value ) return '—';
		return new Intl.DateTimeFormat( undefined, includeTime
			? { dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC' }
			: { dateStyle: 'medium', timeZone: 'UTC' }
		).format( new Date( value ) );
	}

	function createCell( label, value, className = '' ) {
		const cell = document.createElement( 'td' );
		cell.dataset.label = label;
		cell.className = className;
		cell.textContent = value ?? '—';
		return cell;
	}

	function emptyRow( body, columns, message ) {
		const row = document.createElement( 'tr' );
		const cell = document.createElement( 'td' );
		cell.colSpan = columns;
		cell.textContent = message;
		row.append( cell );
		body.replaceChildren( row );
	}

	function comparison( current, previous ) {
		const now = Number( current );
		const before = Number( previous );
		if ( 0 === before ) return 0 === now ? __( 'No change', 'promoguard-for-woocommerce' ) : __( 'New in this period', 'promoguard-for-woocommerce' );
		const percent = ( ( now - before ) / Math.abs( before ) ) * 100;
		return sprintf( __( '%1$s%2$s%% vs previous period', 'promoguard-for-woocommerce' ), percent > 0 ? '+' : '', percent.toFixed( 1 ) );
	}

	function metric( label, value, previousValue = null ) {
		const article = document.createElement( 'article' );
		article.className = 'promoguard-workspace__metric';
		const name = document.createElement( 'span' );
		const amount = document.createElement( 'strong' );
		name.textContent = label;
		amount.textContent = value;
		article.append( name, amount );
		if ( null !== previousValue ) {
			const delta = document.createElement( 'small' );
			delta.textContent = previousValue;
			article.append( delta );
		}
		return article;
	}

	function renderSummary( data ) {
		const container = byId( 'promoguard-report-currency-sections' );
		const fragment = document.createDocumentFragment();
		if ( 0 === data.currencies.length ) {
			const empty = document.createElement( 'div' );
			empty.className = 'promoguard-reports__empty';
			empty.textContent = __( 'No promotion spending was recorded in this period. Try a wider date range.', 'promoguard-for-woocommerce' );
			fragment.append( empty );
		}
		data.currencies.forEach( ( item ) => {
			const section = document.createElement( 'section' );
			section.className = 'promoguard-reports__currency';
			const heading = document.createElement( 'h3' );
			heading.textContent = sprintf( __( '%s promotion performance', 'promoguard-for-woocommerce' ), item.currency );
			const metrics = document.createElement( 'div' );
			metrics.className = 'promoguard-workspace__metrics promoguard-reports__metrics';
			const previous = item.previous || {};
			metrics.append(
				metric( __( 'Net promotion cost', 'promoguard-for-woocommerce' ), formatMoney( item.total_promotion_cost, item.currency ), comparison( item.total_promotion_cost, previous.total_promotion_cost ) ),
				metric( __( 'Coupon cost', 'promoguard-for-woocommerce' ), formatMoney( item.net_coupon_cost, item.currency ), comparison( item.net_coupon_cost, previous.net_coupon_cost ) ),
				metric( __( 'Store credit used (net)', 'promoguard-for-woocommerce' ), formatMoney( item.net_credit_cost, item.currency ), comparison( item.net_credit_cost, previous.net_credit_cost ) ),
				metric( __( 'Outstanding store credit', 'promoguard-for-woocommerce' ), formatMoney( item.outstanding_credit, item.currency ) ),
				metric( __( 'Orders using promotions', 'promoguard-for-woocommerce' ), formatCount( item.assisted_orders ), comparison( item.assisted_orders, previous.assisted_orders ) ),
				metric( __( 'Customers reached', 'promoguard-for-woocommerce' ), formatCount( item.unique_customers ), comparison( item.unique_customers, previous.unique_customers ) ),
				metric( __( 'Revenue on assisted orders', 'promoguard-for-woocommerce' ), formatMoney( item.net_revenue, item.currency ), comparison( item.net_revenue, previous.net_revenue ) ),
				metric( __( 'Promotion cost rate', 'promoguard-for-woocommerce' ), null === item.promotion_cost_rate ? '—' : `${ item.promotion_cost_rate }%` )
			);
			section.append( heading, metrics );
			fragment.append( section );
		} );
		container.replaceChildren( fragment );
		renderCredit( data.currencies );
		renderTrend( data.trend );
	}

	function renderCredit( items ) {
		const body = byId( 'promoguard-report-credit-rows' );
		if ( 0 === items.length ) return emptyRow( body, 8, __( 'No store-credit figures are available for this selection.', 'promoguard-for-woocommerce' ) );
		const fragment = document.createDocumentFragment();
		items.forEach( ( item ) => {
			const row = document.createElement( 'tr' );
			row.append(
				createCell( __( 'Currency', 'promoguard-for-woocommerce' ), item.currency ),
				createCell( __( 'Issued', 'promoguard-for-woocommerce' ), formatMoney( item.credit_issued, item.currency ) ),
				createCell( __( 'Used', 'promoguard-for-woocommerce' ), formatMoney( item.credit_used, item.currency ) ),
				createCell( __( 'Refunded', 'promoguard-for-woocommerce' ), formatMoney( item.credit_refunded, item.currency ) ),
				createCell( __( 'Withdrawn', 'promoguard-for-woocommerce' ), formatMoney( item.credit_withdrawn, item.currency ) ),
				createCell( __( 'Outstanding', 'promoguard-for-woocommerce' ), formatMoney( item.outstanding_credit, item.currency ) ),
				createCell( __( 'Reserved', 'promoguard-for-woocommerce' ), formatMoney( item.reserved_credit, item.currency ) ),
				createCell( __( 'Available', 'promoguard-for-woocommerce' ), formatMoney( item.available_credit, item.currency ) )
			);
			fragment.append( row );
		} );
		body.replaceChildren( fragment );
	}

	function renderSpendRewards( data ) {
		const body = byId( 'promoguard-report-spend-reward-rows' );
		if ( 0 === data.currencies.length ) return emptyRow( body, 8, __( 'No spend-reward activity has been recorded.', 'promoguard-for-woocommerce' ) );
		const fragment = document.createDocumentFragment();
		data.currencies.forEach( ( item ) => {
			const row = document.createElement( 'tr' );
			row.append(
				createCell( __( 'Currency', 'promoguard-for-woocommerce' ), item.currency ),
				createCell( __( 'Qualifying spend', 'promoguard-for-woocommerce' ), formatMoney( item.qualifying_net_spend, item.currency ) ),
				createCell( __( 'Issued', 'promoguard-for-woocommerce' ), formatMoney( item.rewards_issued, item.currency ) ),
				createCell( __( 'Reversed', 'promoguard-for-woocommerce' ), formatMoney( item.rewards_reversed, item.currency ) ),
				createCell( __( 'Net liability', 'promoguard-for-woocommerce' ), formatMoney( item.net_reward_liability, item.currency ) ),
				createCell( __( 'Progressing', 'promoguard-for-woocommerce' ), formatCount( item.customers_progressing ) ),
				createCell( __( 'Qualified', 'promoguard-for-woocommerce' ), formatCount( item.customers_qualified ) ),
				createCell( __( 'Pending recovery', 'promoguard-for-woocommerce' ), `${ formatCount( item.pending_recovery_count ) } · ${ formatMoney( item.pending_recovery_amount, item.currency ) }` )
			);
			fragment.append( row );
		} );
		body.replaceChildren( fragment );
	}

	function renderTrend( items ) {
		const body = byId( 'promoguard-report-trend-rows' );
		if ( 0 === items.length ) return emptyRow( body, 5, __( 'No daily promotion movement in this period.', 'promoguard-for-woocommerce' ) );
		const fragment = document.createDocumentFragment();
		items.forEach( ( item ) => {
			const restored = Number( item.credit_refunded ) + Number( item.coupon_refunded );
			const row = document.createElement( 'tr' );
			row.append(
				createCell( __( 'Date', 'promoguard-for-woocommerce' ), formatDate( `${ item.activity_date }T00:00:00Z`, false ) ),
				createCell( __( 'Currency', 'promoguard-for-woocommerce' ), item.currency ),
				createCell( __( 'Coupon cost', 'promoguard-for-woocommerce' ), formatMoney( item.coupon_cost, item.currency ) ),
				createCell( __( 'Credit used', 'promoguard-for-woocommerce' ), formatMoney( item.credit_used, item.currency ) ),
				createCell( __( 'Restored', 'promoguard-for-woocommerce' ), formatMoney( restored, item.currency ) )
			);
			fragment.append( row );
		} );
		body.replaceChildren( fragment );
	}

	function campaignCost( currencies ) {
		if ( ! currencies?.length ) return __( 'No monetary usage', 'promoguard-for-woocommerce' );
		return currencies.map( ( item ) => formatMoney( item.discount_amount, item.currency ) ).join( ' · ' );
	}

	function renderCampaigns( data ) {
		const body = byId( 'promoguard-analytics-campaign-rows' );
		if ( 0 === data.items.length ) emptyRow( body, 7, __( 'No campaign coupon activity in this period.', 'promoguard-for-woocommerce' ) );
		else {
			const fragment = document.createDocumentFragment();
			data.items.forEach( ( item ) => {
				const row = document.createElement( 'tr' );
				row.append(
					createCell( __( 'Campaign', 'promoguard-for-woocommerce' ), `${ item.campaign_name } (#${ item.campaign_id })` ),
					createCell( __( 'Redemptions', 'promoguard-for-woocommerce' ), formatCount( item.redemptions ) ),
					createCell( __( 'Customers', 'promoguard-for-woocommerce' ), formatCount( item.unique_customers ) ),
					createCell( __( 'Orders', 'promoguard-for-woocommerce' ), formatCount( item.campaign_orders ) ),
					createCell( __( 'Restored', 'promoguard-for-woocommerce' ), formatCount( item.refunds ) ),
					createCell( __( 'Denials', 'promoguard-for-woocommerce' ), formatCount( item.denials ) ),
					createCell( __( 'Coupon cost', 'promoguard-for-woocommerce' ), campaignCost( item.currencies ) )
				);
				fragment.append( row );
			} );
			body.replaceChildren( fragment );
		}
		state.campaigns.page = data.page;
		state.campaigns.confirmedPage = data.page;
		state.campaigns.pages = Math.max( 1, Math.ceil( data.total / data.per_page ) );
		byId( 'promoguard-analytics-campaign-page-status' ).textContent = sprintf( __( 'Page %1$d of %2$d', 'promoguard-for-woocommerce' ), state.campaigns.page, state.campaigns.pages );
		byId( 'promoguard-analytics-campaign-status' ).textContent = sprintf(
			_n( '%d campaign has activity.', '%d campaigns have activity.', data.total, 'promoguard-for-woocommerce' ),
			data.total
		);
		updatePagination();
	}

	function renderCustomers( data ) {
		const body = byId( 'promoguard-report-customer-rows' );
		if ( 0 === data.items.length ) emptyRow( body, 7, __( 'No customer promotion activity in this period.', 'promoguard-for-woocommerce' ) );
		else {
			const fragment = document.createDocumentFragment();
			data.items.forEach( ( item ) => {
				const row = document.createElement( 'tr' );
				row.append(
					createCell( __( 'Customer', 'promoguard-for-woocommerce' ), `${ item.display_name } · ${ item.user_email } (#${ item.wp_user_id })` ),
					createCell( __( 'Currency', 'promoguard-for-woocommerce' ), item.currency ),
					createCell( __( 'Credit used', 'promoguard-for-woocommerce' ), formatMoney( item.credit_used, item.currency ) ),
					createCell( __( 'Credit refunded', 'promoguard-for-woocommerce' ), formatMoney( item.credit_refunded, item.currency ) ),
					createCell( __( 'Coupon cost', 'promoguard-for-woocommerce' ), formatMoney( item.coupon_cost, item.currency ) ),
					createCell( __( 'Coupon redemptions', 'promoguard-for-woocommerce' ), formatCount( item.coupon_redemptions ) ),
					createCell( __( 'Current balance', 'promoguard-for-woocommerce' ), formatMoney( item.outstanding_credit, item.currency ) )
				);
				fragment.append( row );
			} );
			body.replaceChildren( fragment );
		}
		state.customers.page = data.page;
		state.customers.confirmedPage = data.page;
		state.customers.hasNext = data.has_next;
		byId( 'promoguard-report-customer-page-status' ).textContent = sprintf( __( 'Page %d', 'promoguard-for-woocommerce' ), data.page );
		byId( 'promoguard-report-customer-status' ).textContent = sprintf(
			_n( '%d customer shown.', '%d customers shown.', data.items.length, 'promoguard-for-woocommerce' ),
			data.items.length
		);
		updatePagination();
	}

	const eventLabels = {
		coupon_consumed: __( 'Coupon used', 'promoguard-for-woocommerce' ),
		coupon_restored: __( 'Coupon restored', 'promoguard-for-woocommerce' ),
		coupon_denied: __( 'Coupon denied', 'promoguard-for-woocommerce' ),
		credit_redemption: __( 'Store credit used', 'promoguard-for-woocommerce' ),
		credit_refund_restore: __( 'Store credit refunded', 'promoguard-for-woocommerce' ),
		credit_admin_grant: __( 'Store credit added', 'promoguard-for-woocommerce' ),
		credit_admin_withdraw: __( 'Store credit withdrawn', 'promoguard-for-woocommerce' ),
		credit_spend_reward: __( 'Spend reward issued', 'promoguard-for-woocommerce' ),
		credit_spend_reward_reversal: __( 'Spend reward reversed', 'promoguard-for-woocommerce' ),
		credit_spend_reward_recovery: __( 'Spend reward recovered', 'promoguard-for-woocommerce' ),
		spend_reward_contribution: __( 'Qualifying spend recalculated', 'promoguard-for-woocommerce' ),
		spend_reward_rule_changed: __( 'Spend-reward rule changed', 'promoguard-for-woocommerce' ),
		staff_spend_reward_recover: __( 'Pending reward recovered', 'promoguard-for-woocommerce' ),
		staff_spend_reward_waive: __( 'Pending reward waived', 'promoguard-for-woocommerce' ),
		credit_signup_bonus: __( 'Signup credit granted', 'promoguard-for-woocommerce' ),
	};

	function renderActivity( append = false ) {
		const body = byId( 'promoguard-report-activity-rows' );
		if ( 0 === state.activity.items.length ) return emptyRow( body, 7, __( 'No promotion activity matches this period.', 'promoguard-for-woocommerce' ) );
		const fragment = document.createDocumentFragment();
		const items = append ? state.activity.items.slice( body.rows.length ) : state.activity.items;
		items.forEach( ( item ) => {
			const row = document.createElement( 'tr' );
			const campaign = [ item.campaign_name, item.coupon_code ].filter( Boolean ).join( ' · ' );
			const explanation = [ item.reference, item.description ].filter( Boolean ).join( ' — ' );
			row.append(
				createCell( __( 'When', 'promoguard-for-woocommerce' ), formatDate( `${ item.event_at.replace( ' ', 'T' ) }Z` ) ),
				createCell( __( 'Event', 'promoguard-for-woocommerce' ), eventLabels[ item.event_type ] || String( item.event_type ).replaceAll( '_', ' ' ) ),
				createCell( __( 'Customer', 'promoguard-for-woocommerce' ), item.customer_user_id ? `#${ item.customer_user_id }` : '—' ),
				createCell( __( 'Campaign / coupon', 'promoguard-for-woocommerce' ), campaign || '—' ),
				createCell( __( 'Order', 'promoguard-for-woocommerce' ), item.order_id ? `#${ item.order_id }` : '—' ),
				createCell( __( 'Amount', 'promoguard-for-woocommerce' ), null === item.amount ? '—' : formatMoney( item.amount, item.currency ) ),
				createCell( __( 'Reference / explanation', 'promoguard-for-woocommerce' ), explanation || '—' )
			);
			fragment.append( row );
		} );
		if ( append ) body.append( fragment ); else body.replaceChildren( fragment );
		byId( 'promoguard-report-export' ).disabled = false;
	}

	function renderHealth( health ) {
		const container = byId( 'promoguard-report-health' );
		const list = document.createElement( 'dl' );
		[
			[ __( 'Store-credit ledger entries', 'promoguard-for-woocommerce' ), formatCount( health.credit_events ) ],
			[ __( 'Store-credit coverage', 'promoguard-for-woocommerce' ), `${ formatDate( health.credit_earliest, false ) } – ${ formatDate( health.credit_latest, false ) }` ],
			[ __( 'Coupon usage entries', 'promoguard-for-woocommerce' ), formatCount( health.coupon_events ) ],
			[ __( 'Coupon coverage', 'promoguard-for-woocommerce' ), `${ formatDate( health.coupon_earliest, false ) } – ${ formatDate( health.coupon_latest, false ) }` ],
		].forEach( ( [ term, description ] ) => {
			const dt = document.createElement( 'dt' );
			const dd = document.createElement( 'dd' );
			dt.textContent = term;
			dd.textContent = description;
			list.append( dt, dd );
		} );
		container.replaceChildren( list );
	}

	function updatePagination() {
		byId( 'promoguard-analytics-campaign-previous' ).disabled = state.loading.has( 'campaigns' ) || state.campaigns.page <= 1;
		byId( 'promoguard-analytics-campaign-next' ).disabled = state.loading.has( 'campaigns' ) || state.campaigns.page >= state.campaigns.pages;
		byId( 'promoguard-report-customer-previous' ).disabled = state.loading.has( 'customers' ) || state.customers.page <= 1;
		byId( 'promoguard-report-customer-next' ).disabled = state.loading.has( 'customers' ) || ! state.customers.hasNext;
	}

	async function loadSection( section, force = false ) {
		if ( state.loading.has( section ) || ( state.loaded.has( section ) && ! force ) ) return;
		state.loading.add( section );
		clearError();
		byId( 'promoguard-analytics-status' ).textContent = __( 'Loading report…', 'promoguard-for-woocommerce' );
		updatePagination();
		try {
			if ( 'overview' === section || 'credit' === section ) {
				renderSummary( await request( reportPath( '/reports/summary' ) ) );
				state.loaded.add( 'overview' );
				state.loaded.add( 'credit' );
			} else if ( 'campaigns' === section ) {
				const allowed = new Set( [ 'starts_at_gmt', 'ends_at_gmt', 'campaign_id' ] );
				renderCampaigns( await request( reportPath( '/analytics/campaigns', { page: state.campaigns.page, per_page: state.campaigns.perPage }, allowed ) ) );
			} else if ( 'rewards' === section ) {
				renderSpendRewards( await request( '/reports/spend-rewards' ) );
			} else if ( 'customers' === section ) {
				renderCustomers( await request( reportPath( '/reports/customers', { page: state.customers.page, per_page: state.customers.perPage } ) ) );
			} else if ( 'audit' === section ) {
				const [ activity, health ] = await Promise.all( [ request( reportPath( '/reports/activity', { limit: 50 } ) ), request( '/reports/data-health' ) ] );
				state.activity.items = activity.items;
				state.activity.cursor = activity.cursor;
				renderActivity();
				renderHealth( health );
				byId( 'promoguard-report-activity-more' ).hidden = ! activity.has_more;
				byId( 'promoguard-report-activity-status' ).textContent = sprintf( __( '%d activity records loaded.', 'promoguard-for-woocommerce' ), activity.items.length );
			}
			state.loaded.add( section );
			byId( 'promoguard-analytics-status' ).textContent = __( 'Report is up to date.', 'promoguard-for-woocommerce' );
		} catch ( error ) {
			showError( error );
			byId( 'promoguard-analytics-status' ).textContent = __( 'This report could not be loaded.', 'promoguard-for-woocommerce' );
			state.campaigns.page = state.campaigns.confirmedPage;
			state.customers.page = state.customers.confirmedPage;
		} finally {
			state.loading.delete( section );
			updatePagination();
		}
	}

	async function loadMoreActivity() {
		if ( ! state.activity.cursor || state.loading.has( 'activity-more' ) ) return;
		state.loading.add( 'activity-more' );
		const button = byId( 'promoguard-report-activity-more' );
		button.disabled = true;
		try {
			const data = await request( reportPath( '/reports/activity', { limit: 50, cursor: state.activity.cursor } ) );
			state.activity.items.push( ...data.items );
			state.activity.cursor = data.cursor;
			renderActivity( true );
			button.hidden = ! data.has_more;
			byId( 'promoguard-report-activity-status' ).textContent = sprintf( __( '%d activity records loaded.', 'promoguard-for-woocommerce' ), state.activity.items.length );
		} catch ( error ) {
			showError( error );
		} finally {
			state.loading.delete( 'activity-more' );
			button.disabled = false;
		}
	}

	function setTab( name ) {
		state.activeTab = name;
		root.querySelectorAll( '[data-promoguard-analytics-tab]' ).forEach( ( tab ) => {
			const active = tab.dataset.promoguardAnalyticsTab === name;
			tab.classList.toggle( 'is-active', active );
			if ( active ) tab.setAttribute( 'aria-current', 'page' ); else tab.removeAttribute( 'aria-current' );
		} );
		root.querySelectorAll( '[data-promoguard-analytics-panel]' ).forEach( ( panel ) => {
			panel.hidden = panel.dataset.promoguardAnalyticsPanel !== name;
		} );
		loadSection( name );
	}

	function resetReports() {
		state.loaded.clear();
		state.campaigns.page = 1;
		state.customers.page = 1;
		state.activity = { cursor: null, items: [] };
		loadSection( 'overview', true );
		if ( 'overview' !== state.activeTab ) loadSection( state.activeTab, true );
	}

	function applyPreset( days ) {
		const end = new Date();
		const start = new Date( end.getTime() - ( days * 86400000 ) );
		byId( 'promoguard-analytics-start' ).value = start.toISOString().slice( 0, 16 );
		byId( 'promoguard-analytics-end' ).value = end.toISOString().slice( 0, 16 );
		resetReports();
	}

	function csvValue( value ) {
		return `"${ String( value ?? '' ).replaceAll( '"', '""' ) }"`;
	}

	function exportActivity() {
		const columns = [ 'event_at', 'event_type', 'customer_user_id', 'campaign_name', 'campaign_id', 'coupon_code', 'order_id', 'amount', 'currency', 'reference', 'description', 'status' ];
		const lines = [ columns.join( ',' ), ...state.activity.items.map( ( item ) => columns.map( ( column ) => csvValue( item[ column ] ) ).join( ',' ) ) ];
		const blob = new Blob( [ `\uFEFF${ lines.join( '\r\n' ) }` ], { type: 'text/csv;charset=utf-8' } );
		const link = document.createElement( 'a' );
		link.href = URL.createObjectURL( blob );
		link.download = `promoguard-activity-${ new Date().toISOString().slice( 0, 10 ) }.csv`;
		link.click();
		URL.revokeObjectURL( link.href );
	}

	root.querySelectorAll( '[data-promoguard-analytics-tab]' ).forEach( ( tab ) => tab.addEventListener( 'click', () => setTab( tab.dataset.promoguardAnalyticsTab ) ) );
	root.querySelectorAll( '[data-promoguard-period]' ).forEach( ( button ) => button.addEventListener( 'click', () => applyPreset( Number( button.dataset.promoguardPeriod ) ) ) );
	byId( 'promoguard-analytics-filters' )?.addEventListener( 'submit', ( event ) => { event.preventDefault(); resetReports(); } );
	byId( 'promoguard-analytics-filters' )?.addEventListener( 'reset', () => window.setTimeout( resetReports, 0 ) );
	byId( 'promoguard-analytics-refresh' )?.addEventListener( 'click', resetReports );
	byId( 'promoguard-analytics-error' )?.querySelector( '[data-promoguard-retry]' )?.addEventListener( 'click', () => loadSection( state.activeTab, true ) );
	byId( 'promoguard-report-activity-more' )?.addEventListener( 'click', loadMoreActivity );
	byId( 'promoguard-report-export' )?.addEventListener( 'click', exportActivity );
	byId( 'promoguard-analytics-campaign-previous' )?.addEventListener( 'click', () => { state.campaigns.page -= 1; loadSection( 'campaigns', true ); } );
	byId( 'promoguard-analytics-campaign-next' )?.addEventListener( 'click', () => { state.campaigns.page += 1; loadSection( 'campaigns', true ); } );
	byId( 'promoguard-report-customer-previous' )?.addEventListener( 'click', () => { state.customers.page -= 1; loadSection( 'customers', true ); } );
	byId( 'promoguard-report-customer-next' )?.addEventListener( 'click', () => { state.customers.page += 1; loadSection( 'customers', true ); } );
	root.addEventListener( 'promoguard:view-change', ( event ) => {
		if ( 'analytics' === event.detail?.view ) loadSection( state.activeTab );
	} );
	if ( [ 'analytics', 'dashboard', 'usages', 'decisions' ].includes( window.location.hash.slice( 1 ) ) ) loadSection( 'overview' );
}() );
