/** PromoGuard customer promotion administration. */
( function () {
	'use strict';

	const config = window.PromoGuardAdmin;
	const root = config ? document.getElementById( config.rootId ) : null;
	const view = document.getElementById( 'promoguard-view-customers' );
	if ( ! root || ! view || ! window.wp?.i18n ) {
		return;
	}

	const { __, sprintf } = window.wp.i18n;
	const byId = ( id ) => document.getElementById( id );
	const state = { loaded: false, loading: false, page: 1, pages: 1, perPage: 20, search: '', userId: null };

	function buildRequestUrl( path ) {
		const url = new URL( config.restUrl, window.location.origin );
		const [ routePath, query = '' ] = path.split( '?' );
		const restRoute = url.searchParams.get( 'rest_route' );
		if ( null !== restRoute ) {
			url.searchParams.set( 'rest_route', `${ restRoute.replace( /\/$/, '' ) }${ routePath }` );
		} else {
			url.pathname = `${ url.pathname.replace( /\/$/, '' ) }${ routePath }`;
		}
		new URLSearchParams( query ).forEach( ( value, key ) => url.searchParams.set( key, value ) );
		return url.toString();
	}

	async function request( path, options = {} ) {
		const response = await window.fetch( buildRequestUrl( path ), {
			...options,
			credentials: 'same-origin',
			headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce, ...options.headers },
		} );
		const data = await response.json();
		if ( ! response.ok ) {
			throw new Error( data?.message || __( 'PromoGuard could not complete the request.', 'promoguard-for-woocommerce' ) );
		}
		return data;
	}

	function createCell( label, text = '', className = '' ) {
		const cell = document.createElement( 'td' );
		cell.dataset.label = label;
		cell.className = className;
		cell.textContent = text;
		return cell;
	}

	function formatMoney( amount, currency ) {
		try {
			return new Intl.NumberFormat( undefined, { style: 'currency', currency, currencyDisplay: 'code' } ).format( Number( amount ) );
		} catch ( error ) {
			return `${ currency } ${ amount }`;
		}
	}

	function formatDate( value ) {
		return value ? new Intl.DateTimeFormat( undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC' } ).format( new Date( value.replace( ' ', 'T' ).replace( /Z?$/, 'Z' ) ) ) : '—';
	}

	function moneyLines( values, amountKey = 'balance' ) {
		if ( ! values?.length ) {
			return __( 'None', 'promoguard-for-woocommerce' );
		}
		return values.map( ( item ) => formatMoney( item[ amountKey ], item.currency ) ).join( ', ' );
	}

	function accessLabel( controls ) {
		if ( controls.store_credit_blocked && controls.campaigns_blocked ) {
			return __( 'All promotions suspended', 'promoguard-for-woocommerce' );
		}
		if ( controls.store_credit_blocked ) {
			return __( 'Store credit suspended', 'promoguard-for-woocommerce' );
		}
		if ( controls.campaigns_blocked ) {
			return __( 'Campaign coupons suspended', 'promoguard-for-woocommerce' );
		}
		return __( 'Active', 'promoguard-for-woocommerce' );
	}

	function renderCustomers( data ) {
		const fragment = document.createDocumentFragment();
		data.items.forEach( ( customer ) => {
			const row = document.createElement( 'tr' );
			const identity = createCell( __( 'Customer', 'promoguard-for-woocommerce' ), '', 'promoguard-admin__identity' );
			const name = document.createElement( 'strong' );
			const email = document.createElement( 'code' );
			name.textContent = customer.display_name || sprintf( __( 'Customer #%d', 'promoguard-for-woocommerce' ), customer.user_id );
			email.textContent = `${ customer.email } · #${ customer.user_id }`;
			identity.append( name, email );
			const usage = customer.campaign_usage;
			const spend = customer.spend_reward;
			const action = createCell( __( 'Actions', 'promoguard-for-woocommerce' ) );
			const button = document.createElement( 'button' );
			button.className = 'button button-small';
			button.type = 'button';
			button.dataset.customerId = String( customer.user_id );
			button.textContent = __( 'View and manage', 'promoguard-for-woocommerce' );
			action.append( button );
			row.append(
				identity,
				createCell( __( 'Store credit', 'promoguard-for-woocommerce' ), moneyLines( customer.credit ), 'promoguard-admin__number' ),
				createCell( __( 'Campaign usage', 'promoguard-for-woocommerce' ), sprintf( __( '%1$d redemptions · %2$d coupons', 'promoguard-for-woocommerce' ), usage.redemptions, usage.coupons ) ),
				createCell( __( 'Spend reward', 'promoguard-for-woocommerce' ), spend.currency ? sprintf( __( '%1$s qualifying · %2$d earned · %3$s pending', 'promoguard-for-woocommerce' ), formatMoney( spend.qualifying_spend, spend.currency ), spend.earned, formatMoney( spend.pending_recovery, spend.currency ) ) : __( 'No active progress', 'promoguard-for-woocommerce' ) ),
				createCell( __( 'Access', 'promoguard-for-woocommerce' ), accessLabel( customer.controls ) ),
				action
			);
			fragment.append( row );
		} );
		byId( 'promoguard-customer-rows' ).replaceChildren( fragment );
		state.pages = Math.max( 1, Math.ceil( data.total / data.per_page ) );
		state.page = data.page;
		byId( 'promoguard-customer-status' ).textContent = data.total ? sprintf( __( '%d customers found.', 'promoguard-for-woocommerce' ), data.total ) : __( 'No matching customers found.', 'promoguard-for-woocommerce' );
		byId( 'promoguard-customer-page-status' ).textContent = sprintf( __( 'Page %1$d of %2$d', 'promoguard-for-woocommerce' ), state.page, state.pages );
		updatePagination();
	}

	function updatePagination() {
		byId( 'promoguard-customer-previous' ).disabled = state.loading || state.page <= 1;
		byId( 'promoguard-customer-next' ).disabled = state.loading || state.page >= state.pages;
	}

	async function loadCustomers( force = false ) {
		if ( state.loading || ( state.loaded && ! force ) ) {
			return;
		}
		state.loading = true;
		byId( 'promoguard-customer-table' ).setAttribute( 'aria-busy', 'true' );
		byId( 'promoguard-customer-status' ).textContent = __( 'Loading customers…', 'promoguard-for-woocommerce' );
		updatePagination();
		const query = new URLSearchParams( { page: String( state.page ), per_page: String( state.perPage ) } );
		if ( state.search ) query.set( 'search', state.search );
		try {
			renderCustomers( await request( `/administration/customers?${ query.toString() }` ) );
			state.loaded = true;
		} catch ( error ) {
			byId( 'promoguard-customer-status' ).textContent = error.message;
		} finally {
			state.loading = false;
			byId( 'promoguard-customer-table' ).setAttribute( 'aria-busy', 'false' );
			updatePagination();
		}
	}

	function renderRows( bodyId, rows, columns ) {
		const body = byId( bodyId );
		const fragment = document.createDocumentFragment();
		if ( ! rows.length ) {
			const row = document.createElement( 'tr' );
			const cell = createCell( '', __( 'No records.', 'promoguard-for-woocommerce' ) );
			cell.colSpan = columns.length;
			row.append( cell );
			fragment.append( row );
		} else {
			rows.forEach( ( item ) => {
				const row = document.createElement( 'tr' );
				columns.forEach( ( column ) => row.append( createCell( column.label, column.value( item ) ) ) );
				fragment.append( row );
			} );
		}
		body.replaceChildren( fragment );
	}

	function renderDetail( data ) {
		state.userId = data.user.user_id;
		byId( 'promoguard-customer-detail-title' ).textContent = data.user.display_name || sprintf( __( 'Customer #%d', 'promoguard-for-woocommerce' ), data.user.user_id );
		byId( 'promoguard-customer-detail-summary' ).textContent = `${ data.user.email } · ${ sprintf( __( 'WordPress user #%d', 'promoguard-for-woocommerce' ), data.user.user_id ) }`;
		const balances = data.balances.map( ( balance ) => {
			const card = document.createElement( 'article' );
			const label = document.createElement( 'span' );
			const amount = document.createElement( 'strong' );
			label.textContent = sprintf( __( '%s available', 'promoguard-for-woocommerce' ), balance.currency );
			amount.textContent = formatMoney( balance.available, balance.currency );
			card.append( label, amount );
			return card;
		} );
		if ( ! balances.length ) {
			const empty = document.createElement( 'p' );
			empty.textContent = __( 'No store-credit account has been created for this customer.', 'promoguard-for-woocommerce' );
			balances.push( empty );
		}
		byId( 'promoguard-customer-balances' ).replaceChildren( ...balances );
		const progress = data.spend_reward.current || data.spend_reward.history.find( ( item ) => Number( item.pending_recovery ) > 0 ) || data.spend_reward.history[ 0 ];
		const spendCard = document.createElement( 'article' );
		const spendLabel = document.createElement( 'span' );
		const spendAmount = document.createElement( 'strong' );
		spendLabel.textContent = progress ? sprintf( __( 'Spend reward · rule v%d', 'promoguard-for-woocommerce' ), progress.version ) : __( 'Spend reward', 'promoguard-for-woocommerce' );
		spendAmount.textContent = progress ? sprintf( __( '%1$s qualifying · %2$s remaining · %3$d earned · %4$s pending recovery', 'promoguard-for-woocommerce' ), formatMoney( progress.qualifying_spend, progress.currency ), formatMoney( progress.remaining_amount, progress.currency ), Number( progress.awarded_count ), formatMoney( progress.pending_recovery, progress.currency ) ) : __( 'No progress yet', 'promoguard-for-woocommerce' );
		spendCard.append( spendLabel, spendAmount );
		byId( 'promoguard-customer-spend-reward' ).replaceChildren( spendCard );

		const creditControl = byId( 'promoguard-control-credit' );
		if ( creditControl ) {
			creditControl.checked = data.controls.store_credit_blocked;
			byId( 'promoguard-control-campaigns' ).checked = data.controls.campaigns_blocked;
			byId( 'promoguard-control-reason' ).value = data.controls.reason || '';
		}

		renderRows( 'promoguard-customer-usage-rows', data.usages, [
			{ label: __( 'Campaign', 'promoguard-for-woocommerce' ), value: ( item ) => `${ item.campaign_name } (#${ item.campaign_id })` },
			{ label: __( 'Coupon', 'promoguard-for-woocommerce' ), value: ( item ) => item.coupon_code || '—' },
			{ label: __( 'Order', 'promoguard-for-woocommerce' ), value: ( item ) => `#${ item.order_id }` },
			{ label: __( 'Status', 'promoguard-for-woocommerce' ), value: ( item ) => item.status },
			{ label: __( 'Discount', 'promoguard-for-woocommerce' ), value: ( item ) => formatMoney( item.discount_amount, item.currency ) },
			{ label: __( 'Recorded', 'promoguard-for-woocommerce' ), value: ( item ) => formatDate( item.created_at_gmt ) },
		] );
		renderRows( 'promoguard-customer-ledger-rows', data.ledger, [
			{ label: __( 'Type', 'promoguard-for-woocommerce' ), value: ( item ) => item.type },
			{ label: __( 'Amount', 'promoguard-for-woocommerce' ), value: ( item ) => formatMoney( item.amount, item.currency ) },
			{ label: __( 'Balance', 'promoguard-for-woocommerce' ), value: ( item ) => formatMoney( item.balance, item.currency ) },
			{ label: __( 'Reference', 'promoguard-for-woocommerce' ), value: ( item ) => item.reference },
			{ label: __( 'Description', 'promoguard-for-woocommerce' ), value: ( item ) => item.description || '—' },
			{ label: __( 'Recorded', 'promoguard-for-woocommerce' ), value: ( item ) => formatDate( item.created_at_gmt ) },
		] );
		renderRows( 'promoguard-customer-actions-rows', data.actions, [
			{ label: __( 'Action', 'promoguard-for-woocommerce' ), value: ( item ) => item.action },
			{ label: __( 'Staff user', 'promoguard-for-woocommerce' ), value: ( item ) => `#${ item.actor_user_id }` },
			{ label: __( 'Subject', 'promoguard-for-woocommerce' ), value: ( item ) => item.subject_type },
			{ label: __( 'Amount', 'promoguard-for-woocommerce' ), value: ( item ) => item.amount && item.currency ? formatMoney( item.amount, item.currency ) : '—' },
			{ label: __( 'Reason', 'promoguard-for-woocommerce' ), value: ( item ) => item.reason || '—' },
			{ label: __( 'Recorded', 'promoguard-for-woocommerce' ), value: ( item ) => formatDate( item.created_at_gmt ) },
		] );
		byId( 'promoguard-customer-detail' ).hidden = false;
		byId( 'promoguard-customer-detail' ).scrollIntoView( { block: 'start' } );
	}

	async function loadCustomer( userId ) {
		byId( 'promoguard-customer-status' ).textContent = __( 'Loading customer promotion profile…', 'promoguard-for-woocommerce' );
		try {
			renderDetail( await request( `/administration/customers/${ userId }` ) );
			byId( 'promoguard-customer-status' ).textContent = __( 'Customer promotion profile loaded.', 'promoguard-for-woocommerce' );
		} catch ( error ) {
			byId( 'promoguard-customer-status' ).textContent = error.message;
		}
	}

	function showNotice( message, type = 'success' ) {
		const notice = byId( 'promoguard-customer-notice' );
		notice.className = `notice inline notice-${ type }`;
		notice.replaceChildren( Object.assign( document.createElement( 'p' ), { textContent: message } ) );
		notice.hidden = false;
	}

	view.addEventListener( 'click', ( event ) => {
		const trigger = event.target instanceof Element ? event.target.closest( '[data-customer-id]' ) : null;
		if ( trigger ) loadCustomer( Number( trigger.dataset.customerId ) );
	} );
	byId( 'promoguard-customer-detail-close' ).addEventListener( 'click', () => {
		state.userId = null;
		byId( 'promoguard-customer-detail' ).hidden = true;
	} );
	byId( 'promoguard-customer-search-form' ).addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		state.search = byId( 'promoguard-customer-search' ).value.trim();
		state.page = 1;
		state.loaded = false;
		loadCustomers( true );
	} );
	byId( 'promoguard-customer-search-form' ).addEventListener( 'reset', () => window.setTimeout( () => {
		state.search = '';
		state.page = 1;
		state.loaded = false;
		loadCustomers( true );
	}, 0 ) );
	byId( 'promoguard-customer-previous' ).addEventListener( 'click', () => { if ( state.page > 1 ) { state.page -= 1; state.loaded = false; loadCustomers( true ); } } );
	byId( 'promoguard-customer-next' ).addEventListener( 'click', () => { if ( state.page < state.pages ) { state.page += 1; state.loaded = false; loadCustomers( true ); } } );

	byId( 'promoguard-credit-adjustment-form' )?.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		if ( ! state.userId || ! event.currentTarget.reportValidity() ) return;
		const form = new window.FormData( event.currentTarget );
		const action = String( form.get( 'action' ) );
		const message = 'withdraw' === action ? __( 'Withdraw this amount? The action will be recorded permanently.', 'promoguard-for-woocommerce' ) : __( 'Add this store credit? The action will be recorded permanently.', 'promoguard-for-woocommerce' );
		if ( ! window.confirm( message ) ) return;
		const adjustmentForm = event.currentTarget;
		const submit = adjustmentForm.querySelector( '[type="submit"]' );
		const currency = byId( 'promoguard-credit-currency' ).value;
		submit.disabled = true;
		try {
			await request( `/administration/customers/${ state.userId }/credit-adjustments`, { method: 'POST', body: JSON.stringify( Object.fromEntries( form ) ) } );
			adjustmentForm.reset();
			byId( 'promoguard-credit-currency' ).value = currency;
			showNotice( __( 'Store-credit adjustment recorded.', 'promoguard-for-woocommerce' ) );
			await loadCustomer( state.userId );
			state.loaded = false;
		} catch ( error ) {
			showNotice( error.message, 'error' );
		} finally {
			submit.disabled = false;
		}
	} );

	byId( 'promoguard-customer-controls-form' )?.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		if ( ! state.userId ) return;
		const payload = {
			store_credit_blocked: byId( 'promoguard-control-credit' ).checked,
			campaigns_blocked: byId( 'promoguard-control-campaigns' ).checked,
			reason: byId( 'promoguard-control-reason' ).value.trim(),
		};
		if ( ( payload.store_credit_blocked || payload.campaigns_blocked ) && ! window.confirm( __( 'Suspend the selected promotion access for this customer?', 'promoguard-for-woocommerce' ) ) ) return;
		const submit = event.currentTarget.querySelector( '[type="submit"]' );
		submit.disabled = true;
		try {
			await request( `/administration/customers/${ state.userId }/controls`, { method: 'POST', body: JSON.stringify( payload ) } );
			showNotice( __( 'Customer access controls saved.', 'promoguard-for-woocommerce' ) );
			await loadCustomer( state.userId );
			state.loaded = false;
		} catch ( error ) {
			showNotice( error.message, 'error' );
		} finally {
			submit.disabled = false;
		}
	} );

	byId( 'promoguard-spend-recovery-form' )?.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		if ( ! state.userId || ! event.currentTarget.reportValidity() ) return;
		const form = new window.FormData( event.currentTarget );
		const payload = Object.fromEntries( form );
		if ( ! window.confirm( 'waive' === payload.action ? __( 'Permanently waive this pending recovery?', 'promoguard-for-woocommerce' ) : __( 'Recover as much outstanding credit as is currently available?', 'promoguard-for-woocommerce' ) ) ) return;
		const submit = event.currentTarget.querySelector( '[type="submit"]' );
		submit.disabled = true;
		try {
			await request( `/administration/customers/${ state.userId }/spend-reward`, { method: 'POST', body: JSON.stringify( payload ) } );
			event.currentTarget.reset();
			showNotice( __( 'Spend-reward recovery action recorded.', 'promoguard-for-woocommerce' ) );
			await loadCustomer( state.userId );
			state.loaded = false;
		} catch ( error ) {
			showNotice( error.message, 'error' );
		} finally {
			submit.disabled = false;
		}
	} );

	root.addEventListener( 'promoguard:view-change', ( event ) => {
		if ( 'customers' === event.detail?.view ) loadCustomers();
	} );
	if ( 'customers' === window.location.hash.slice( 1 ) ) loadCustomers();
}() );
