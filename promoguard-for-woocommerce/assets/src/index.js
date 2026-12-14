/** PromoGuard campaign administration application. */
( function () {
	'use strict';

	const config = window.PromoGuardAdmin;
	if ( ! config || ! window.wp?.i18n ) {
		return;
	}

	const root = document.getElementById( config.rootId );
	if ( ! root ) {
		return;
	}

	const { __, sprintf } = window.wp.i18n;
	const byId = ( id ) => document.getElementById( id );
	const queryLimits = { assignments: 100, couponSearch: 20 };
	const elements = {
		cancel: byId( 'promoguard-create-cancel' ),
		editArchive: byId( 'promoguard-edit-archive' ),
		editCancel: byId( 'promoguard-edit-cancel' ),
		editDelete: byId( 'promoguard-edit-delete' ),
		editDescription: byId( 'promoguard-edit-description' ),
		editEnds: byId( 'promoguard-edit-ends' ),
		editError: byId( 'promoguard-edit-error' ),
		editForm: byId( 'promoguard-edit-form' ),
		editGoal: byId( 'promoguard-edit-goal' ),
		editId: byId( 'promoguard-edit-id' ),
		editName: byId( 'promoguard-edit-name' ),
		editPanel: byId( 'promoguard-edit-panel' ),
		editPriority: byId( 'promoguard-edit-priority' ),
		editReadonly: byId( 'promoguard-edit-readonly' ),
		editSave: byId( 'promoguard-edit-save' ),
		editSlug: byId( 'promoguard-edit-slug' ),
		editStarts: byId( 'promoguard-edit-starts' ),
		editStatus: byId( 'promoguard-edit-status' ),
		editSummary: byId( 'promoguard-edit-summary' ),
		assignmentRows: byId( 'promoguard-assignment-rows' ),
		assignmentTable: byId( 'promoguard-assignment-table' ),
		assignmentTableWrap: byId( 'promoguard-assignment-table-wrap' ),
		assignmentsRefresh: byId( 'promoguard-assignments-refresh' ),
		assignmentsStatus: byId( 'promoguard-assignments-status' ),
		couponAssign: byId( 'promoguard-coupon-assign' ),
		couponError: byId( 'promoguard-coupon-error' ),
		couponForm: byId( 'promoguard-coupon-form' ),
		couponReassign: byId( 'promoguard-coupon-reassign' ),
		couponSearch: byId( 'promoguard-coupon-search' ),
		couponSearchStatus: byId( 'promoguard-coupon-search-status' ),
		couponSearchSubmit: byId( 'promoguard-coupon-search-submit' ),
		couponSelect: byId( 'promoguard-coupon-select' ),
		empty: byId( 'promoguard-empty' ),
		filter: byId( 'promoguard-status-filter' ),
		form: byId( 'promoguard-create-form' ),
		formError: byId( 'promoguard-form-error' ),
		name: byId( 'promoguard-name' ),
		next: byId( 'promoguard-next' ),
		notice: byId( 'promoguard-notice' ),
		pageStatus: byId( 'promoguard-page-status' ),
		panel: byId( 'promoguard-create-panel' ),
		previous: byId( 'promoguard-previous' ),
		refresh: byId( 'promoguard-refresh' ),
		resultCount: byId( 'promoguard-result-count' ),
		rows: byId( 'promoguard-campaign-rows' ),
		slug: byId( 'promoguard-slug' ),
		table: byId( 'promoguard-campaign-table' ),
		toggle: byId( 'promoguard-create-toggle' ),
	};
	const state = { assignmentLoading: false, campaigns: new Map(), editingId: null, editTrigger: null, loading: false, page: 1, pages: 1, perPage: 20, slugDirty: false, status: '' };
	const statusLabels = {
		active: __( 'Active', 'promoguard-for-woocommerce' ),
		archived: __( 'Archived', 'promoguard-for-woocommerce' ),
		draft: __( 'Draft', 'promoguard-for-woocommerce' ),
		expired: __( 'Expired', 'promoguard-for-woocommerce' ),
		paused: __( 'Paused', 'promoguard-for-woocommerce' ),
		scheduled: __( 'Scheduled', 'promoguard-for-woocommerce' ),
	};

	function setNotice( message, type = 'error' ) {
		elements.notice.classList.remove( 'notice-error', 'notice-success' );
		elements.notice.classList.add( `notice-${ type }` );
		const paragraph = document.createElement( 'p' );
		paragraph.textContent = message;
		elements.notice.replaceChildren( paragraph );
		elements.notice.hidden = false;
	}

	function clearNotice() {
		elements.notice.hidden = true;
		elements.notice.replaceChildren();
	}

	function buildRequestUrl( path ) {
		const url = new URL( config.restUrl, window.location.origin );
		const [ routePath, query = '' ] = path.split( '?' );
		const restRoute = url.searchParams.get( 'rest_route' );

		// Plain permalinks encode the REST route in the query string; pretty permalinks use the pathname.
		if ( null !== restRoute ) {
			url.searchParams.set( 'rest_route', `${ restRoute.replace( /\/$/, '' ) }${ routePath }` );
		} else {
			url.pathname = `${ url.pathname.replace( /\/$/, '' ) }${ routePath }`;
		}

		new URLSearchParams( query ).forEach( ( value, key ) => url.searchParams.set( key, value ) );

		return url.toString();
	}

	function setFormError( message = '' ) {
		elements.formError.textContent = message;
		elements.formError.hidden = ! message;
	}

	async function request( path, options = {} ) {
		const response = await window.fetch( buildRequestUrl( path ), {
			...options,
			credentials: 'same-origin',
			headers: {
				Accept: 'application/json',
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce,
				...options.headers,
			},
		} );
		const data = 204 === response.status ? null : await response.json();
		if ( ! response.ok ) {
			throw new Error( data?.message || __( 'PromoGuard could not complete the request.', 'promoguard-for-woocommerce' ) );
		}
		return data;
	}

	function setLoading( loading ) {
		state.loading = loading;
		root.classList.toggle( 'is-loading', loading );
		elements.table.setAttribute( 'aria-busy', String( loading ) );
		elements.filter.disabled = loading;
		elements.refresh.disabled = loading;
		elements.previous.disabled = loading || state.page <= 1;
		elements.next.disabled = loading || state.page >= state.pages;
	}

	function createCell( label, className = '' ) {
		const cell = document.createElement( 'td' );
		cell.dataset.label = label;
		cell.className = className;
		return cell;
	}

	function formatSchedule( campaign ) {
		const formatter = new Intl.DateTimeFormat( undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC' } );
		const start = campaign.starts_at_gmt ? formatter.format( new Date( campaign.starts_at_gmt ) ) : null;
		const end = campaign.ends_at_gmt ? formatter.format( new Date( campaign.ends_at_gmt ) ) : null;
		if ( start && end ) {
			return sprintf( __( '%1$s to %2$s (UTC)', 'promoguard-for-woocommerce' ), start, end );
		}
		if ( start ) {
			return sprintf( __( 'Starts %s (UTC)', 'promoguard-for-woocommerce' ), start );
		}
		if ( end ) {
			return sprintf( __( 'Ends %s (UTC)', 'promoguard-for-woocommerce' ), end );
		}
		return __( 'No schedule', 'promoguard-for-woocommerce' );
	}

	function setEditError( message = '' ) {
		elements.editError.textContent = message;
		elements.editError.hidden = ! message;
	}

	function setEditBusy( busy ) {
		const campaign = state.campaigns.get( state.editingId );
		const readOnly = 'archived' === campaign?.status;
		elements.editForm.querySelectorAll( 'input:not([type="hidden"]), textarea, select' ).forEach( ( control ) => {
			control.disabled = busy || readOnly;
		} );
		elements.editSave.disabled = busy || readOnly;
		elements.editArchive.disabled = busy;
		elements.editDelete.disabled = busy;
		elements.editCancel.disabled = busy;
	}

	function setCouponError( message = '' ) {
		elements.couponError.textContent = message;
		elements.couponError.hidden = ! message;
	}

	function setAssignmentBusy( busy ) {
		state.assignmentLoading = busy;
		elements.assignmentTable.setAttribute( 'aria-busy', String( busy ) );
		elements.assignmentsRefresh.disabled = busy;
		elements.couponSearch.disabled = busy;
		elements.couponSearchSubmit.disabled = busy;
		elements.couponSelect.disabled = busy || elements.couponSelect.options.length <= 1;
		elements.couponAssign.disabled = busy || ! elements.couponSelect.value;
	}

	function resetCouponSearch() {
		elements.couponForm.reset();
		elements.couponSelect.replaceChildren( new Option( __( 'Search for a coupon first', 'promoguard-for-woocommerce' ), '' ) );
		elements.couponSelect.disabled = true;
		elements.couponAssign.disabled = true;
		elements.couponSearchStatus.textContent = __( 'Search results are limited for performance.', 'promoguard-for-woocommerce' );
		setCouponError();
	}

	function renderAssignments( assignments ) {
		const campaign = state.campaigns.get( state.editingId );
		const readOnly = 'archived' === campaign?.status;
		const fragment = document.createDocumentFragment();

		assignments.forEach( ( assignment ) => {
			const row = document.createElement( 'tr' );
			const coupon = createCell( __( 'Coupon', 'promoguard-for-woocommerce' ), 'promoguard-admin__identity' );
			const code = document.createElement( 'strong' );
			const identifier = document.createElement( 'code' );
			code.textContent = assignment.external_code || __( 'Coupon', 'promoguard-for-woocommerce' );
			identifier.textContent = `#${ assignment.external_id }`;
			coupon.append( code, identifier );
			const label = createCell( __( 'Label', 'promoguard-for-woocommerce' ) );
			label.textContent = assignment.label || '—';
			const channel = createCell( __( 'Channel', 'promoguard-for-woocommerce' ) );
			channel.textContent = assignment.channel || '—';
			const order = createCell( __( 'Order', 'promoguard-for-woocommerce' ), 'promoguard-admin__number' );
			order.textContent = new Intl.NumberFormat().format( assignment.sort_order );
			const actions = createCell( __( 'Actions', 'promoguard-for-woocommerce' ) );
			if ( ! readOnly ) {
				const detach = document.createElement( 'button' );
				detach.className = 'button button-small promoguard-admin__danger';
				detach.dataset.assignmentId = String( assignment.id );
				detach.dataset.couponCode = assignment.external_code || assignment.external_id;
				detach.type = 'button';
				detach.textContent = __( 'Detach', 'promoguard-for-woocommerce' );
				actions.append( detach );
			} else {
				actions.textContent = __( 'Read only', 'promoguard-for-woocommerce' );
			}
			row.append( coupon, label, channel, order, actions );
			fragment.append( row );
		} );
		elements.assignmentRows.replaceChildren( fragment );
		elements.assignmentTableWrap.hidden = 0 === assignments.length;
		elements.assignmentsStatus.textContent = 0 === assignments.length
			? __( 'No coupons are assigned to this campaign.', 'promoguard-for-woocommerce' )
			: sprintf( __( '%d assigned coupons', 'promoguard-for-woocommerce' ), assignments.length );
	}

	async function loadAssignments( campaignId = state.editingId ) {
		if ( null === campaignId ) {
			return;
		}
		setAssignmentBusy( true );
		elements.assignmentsStatus.textContent = __( 'Loading assigned coupons…', 'promoguard-for-woocommerce' );
		try {
			const assignments = await request( `/campaigns/${ campaignId }/promotions?per_page=${ queryLimits.assignments }` );
			// Ignore late responses after the editor is closed or another campaign is opened.
			if ( state.editingId === campaignId ) {
				renderAssignments( assignments );
			}
		} catch ( error ) {
			if ( state.editingId === campaignId ) {
				elements.assignmentsStatus.textContent = error.message;
			}
		} finally {
			if ( state.editingId === campaignId ) {
				setAssignmentBusy( false );
			}
		}
	}

	function inputDate( value ) {
		return value ? value.slice( 0, 16 ) : '';
	}

	function apiDate( value ) {
		return value ? `${ value }:00Z` : null;
	}

	function closeEditor() {
		elements.editPanel.hidden = true;
		setEditError();
		resetCouponSearch();
		elements.assignmentRows.replaceChildren();
		elements.assignmentTableWrap.hidden = true;
		state.editingId = null;
		state.editTrigger?.focus();
		state.editTrigger = null;
	}

	function openEditor( campaignId, trigger ) {
		const campaign = state.campaigns.get( campaignId );
		if ( ! campaign ) {
			return;
		}
		state.editingId = campaignId;
		state.editTrigger = trigger;
		elements.editId.value = String( campaign.id );
		elements.editName.value = campaign.name;
		elements.editSlug.value = campaign.slug;
		elements.editDescription.value = campaign.description || '';
		elements.editGoal.value = campaign.goal || '';
		elements.editPriority.value = String( campaign.priority );
		elements.editStarts.value = inputDate( campaign.starts_at_gmt );
		elements.editEnds.value = inputDate( campaign.ends_at_gmt );
		elements.editStatus.value = 'archived' === campaign.status ? 'draft' : campaign.status;
		elements.editSummary.textContent = sprintf( __( 'Editing %s.', 'promoguard-for-woocommerce' ), campaign.name );
		elements.editReadonly.hidden = 'archived' !== campaign.status;
		elements.editSave.hidden = 'archived' === campaign.status;
		elements.editArchive.hidden = 'archived' === campaign.status;
		elements.editDelete.hidden = 'draft' !== campaign.status;
		elements.editPanel.hidden = false;
		elements.couponForm.hidden = 'archived' === campaign.status;
		resetCouponSearch();
		setEditError();
		setEditBusy( false );
		loadAssignments( campaignId );
		elements.editPanel.scrollIntoView( { block: 'start' } );
		( 'archived' === campaign.status ? elements.editCancel : elements.editName ).focus();
	}

	function renderRows( campaigns ) {
		state.campaigns = new Map( campaigns.map( ( campaign ) => [ campaign.id, campaign ] ) );
		const fragment = document.createDocumentFragment();
		campaigns.forEach( ( campaign ) => {
			const row = document.createElement( 'tr' );
			const identity = createCell( __( 'Campaign', 'promoguard-for-woocommerce' ), 'promoguard-admin__identity' );
			const name = document.createElement( 'strong' );
			const slug = document.createElement( 'code' );
			name.textContent = campaign.name;
			slug.textContent = campaign.slug;
			identity.append( name, slug );

			const status = createCell( __( 'Status', 'promoguard-for-woocommerce' ) );
			const badge = document.createElement( 'span' );
			const effective = statusLabels[ campaign.effective_status ] ? campaign.effective_status : campaign.status;
			badge.className = `promoguard-status promoguard-status--${ effective }`;
			badge.textContent = statusLabels[ effective ] || effective;
			status.append( badge );

			const schedule = createCell( __( 'Schedule', 'promoguard-for-woocommerce' ) );
			schedule.textContent = formatSchedule( campaign );
			const priority = createCell( __( 'Priority', 'promoguard-for-woocommerce' ), 'promoguard-admin__number' );
			priority.textContent = new Intl.NumberFormat().format( campaign.priority );
			const actions = createCell( __( 'Actions', 'promoguard-for-woocommerce' ) );
			const manage = document.createElement( 'button' );
			manage.className = 'button button-small promoguard-manage';
			manage.dataset.campaignId = String( campaign.id );
			manage.type = 'button';
			manage.textContent = 'archived' === campaign.status
				? __( 'View', 'promoguard-for-woocommerce' )
				: __( 'Manage', 'promoguard-for-woocommerce' );
			actions.append( manage );
			row.append( identity, status, schedule, priority, actions );
			fragment.append( row );
		} );
		elements.rows.replaceChildren( fragment );
		elements.table.hidden = 0 === campaigns.length;
		elements.empty.hidden = 0 !== campaigns.length;
	}

	function renderPagination( data ) {
		state.pages = Math.max( 1, Math.ceil( data.total / data.per_page ) );
		elements.resultCount.textContent = sprintf( __( '%d campaigns', 'promoguard-for-woocommerce' ), data.total );
		elements.pageStatus.textContent = sprintf( __( 'Page %1$d of %2$d', 'promoguard-for-woocommerce' ), state.page, state.pages );
	}

	function populateReportCampaignFilters( campaigns ) {
		[ 'promoguard-usage-campaign', 'promoguard-decision-campaign', 'promoguard-analytics-campaign' ].forEach( ( id ) => {
			const select = document.getElementById( id );
			if ( ! select ) return;
			const selected = select.value;
			select.replaceChildren( new Option( __( 'All campaigns', 'promoguard-for-woocommerce' ), '' ) );
			campaigns.forEach( ( campaign ) => select.add( new Option( `${ campaign.name } (${ campaign.status })`, String( campaign.id ) ) ) );
			select.value = selected;
		} );
	}

	async function loadCampaignOptions() {
		try {
			populateReportCampaignFilters( await request( '/administration/campaign-options' ) );
		} catch ( error ) {
			// The reports remain usable without a campaign filter when this secondary request fails.
		}
	}

	async function loadCampaigns() {
		setLoading( true );
		clearNotice();
		const query = new URLSearchParams( { page: String( state.page ), per_page: String( state.perPage ) } );
		if ( state.status ) {
			query.set( 'status', state.status );
		}
		try {
			const data = await request( `/campaigns?${ query.toString() }` );
			renderRows( data.items );
			renderPagination( data );
		} catch ( error ) {
			setNotice( error.message );
			elements.resultCount.textContent = __( 'Campaigns could not be loaded.', 'promoguard-for-woocommerce' );
		} finally {
			setLoading( false );
		}
	}

	function slugify( value ) {
		return value.normalize( 'NFKD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase().trim()
			.replace( /[^a-z0-9]+/g, '-' ).replace( /^-+|-+$/g, '' ).slice( 0, 190 );
	}

	function setCreatePanel( open ) {
		elements.panel.hidden = ! open;
		elements.toggle.setAttribute( 'aria-expanded', String( open ) );
		if ( open ) {
			elements.name.focus();
		} else {
			elements.toggle.focus();
			setFormError();
		}
	}

	elements.rows.addEventListener( 'click', ( event ) => {
		const trigger = event.target instanceof Element ? event.target.closest( '[data-campaign-id]' ) : null;
		if ( ! trigger ) {
			return;
		}
		openEditor( Number( trigger.dataset.campaignId ), trigger );
	} );
	elements.editCancel.addEventListener( 'click', closeEditor );
	elements.editForm.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		setEditError();
		if ( ! elements.editForm.reportValidity() || null === state.editingId ) {
			return;
		}
		const formData = new window.FormData( elements.editForm );
		setEditBusy( true );
		try {
			await request( `/campaigns/${ state.editingId }`, {
				body: JSON.stringify( {
					description: String( formData.get( 'description' ) || '' ).trim(),
					ends_at_gmt: apiDate( String( formData.get( 'ends_at_gmt' ) || '' ) ),
					goal: String( formData.get( 'goal' ) || '' ).trim() || null,
					name: String( formData.get( 'name' ) || '' ).trim(),
					priority: Number( formData.get( 'priority' ) ),
					slug: String( formData.get( 'slug' ) || '' ).trim(),
					starts_at_gmt: apiDate( String( formData.get( 'starts_at_gmt' ) || '' ) ),
					status: String( formData.get( 'status' ) || '' ),
				} ),
				method: 'PATCH',
			} );
			closeEditor();
			await loadCampaigns();
			setNotice( __( 'Campaign updated.', 'promoguard-for-woocommerce' ), 'success' );
		} catch ( error ) {
			setEditError( error.message );
		} finally {
			if ( null !== state.editingId ) {
				setEditBusy( false );
			}
		}
	} );
	elements.editArchive.addEventListener( 'click', async () => {
		if ( null === state.editingId || ! window.confirm( __( 'Archive this campaign? It will become read-only, but its history will be preserved.', 'promoguard-for-woocommerce' ) ) ) {
			return;
		}
		setEditBusy( true );
		try {
			await request( `/campaigns/${ state.editingId }/archive`, { method: 'POST' } );
			closeEditor();
			await loadCampaigns();
			setNotice( __( 'Campaign archived.', 'promoguard-for-woocommerce' ), 'success' );
		} catch ( error ) {
			setEditError( error.message );
			setEditBusy( false );
		}
	} );
	elements.editDelete.addEventListener( 'click', async () => {
		if ( null === state.editingId || ! window.confirm( __( 'Permanently delete this unused Draft campaign? This action cannot be undone.', 'promoguard-for-woocommerce' ) ) ) {
			return;
		}
		setEditBusy( true );
		try {
			await request( `/campaigns/${ state.editingId }`, { method: 'DELETE' } );
			closeEditor();
			await loadCampaigns();
			setNotice( __( 'Draft campaign deleted.', 'promoguard-for-woocommerce' ), 'success' );
		} catch ( error ) {
			setEditError( error.message );
			setEditBusy( false );
		}
	} );
	elements.assignmentsRefresh.addEventListener( 'click', () => loadAssignments() );
	elements.couponSearchSubmit.addEventListener( 'click', async () => {
		setCouponError();
		setAssignmentBusy( true );
		const query = new URLSearchParams( { per_page: String( queryLimits.couponSearch ), search: elements.couponSearch.value.trim() } );
		try {
			const coupons = await request( `/coupons?${ query.toString() }` );
			const placeholder = new Option( 0 === coupons.length ? __( 'No coupons found', 'promoguard-for-woocommerce' ) : __( 'Select a coupon', 'promoguard-for-woocommerce' ), '' );
			const options = coupons.map( ( coupon ) => {
				const option = new Option( coupon.label ? `${ coupon.code } — ${ coupon.label }` : coupon.code, coupon.external_id );
				option.disabled = ! coupon.available;
				return option;
			} );
			elements.couponSelect.replaceChildren( placeholder, ...options );
			elements.couponSearchStatus.textContent = 0 === coupons.length ? __( 'No matching coupons found.', 'promoguard-for-woocommerce' ) : sprintf( __( '%d coupons found. Choose one to assign.', 'promoguard-for-woocommerce' ), coupons.length );
		} catch ( error ) {
			setCouponError( error.message );
		} finally {
			setAssignmentBusy( false );
		}
	} );
	elements.couponSelect.addEventListener( 'change', () => {
		elements.couponAssign.disabled = state.assignmentLoading || ! elements.couponSelect.value;
	} );
	elements.couponSearch.addEventListener( 'keydown', ( event ) => {
		if ( 'Enter' === event.key ) {
			event.preventDefault();
			elements.couponSearchSubmit.click();
		}
	} );
	elements.couponForm.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		setCouponError();
		if ( null === state.editingId || ! elements.couponForm.reportValidity() ) {
			return;
		}
		const campaignId = state.editingId;
		const formData = new window.FormData( elements.couponForm );
		setAssignmentBusy( true );
		try {
			await request( `/campaigns/${ campaignId }/promotions`, {
				body: JSON.stringify( {
					allow_reassignment: elements.couponReassign.checked,
					channel: String( formData.get( 'channel' ) || '' ).trim() || null,
					external_id: String( formData.get( 'external_id' ) || '' ),
					label: String( formData.get( 'label' ) || '' ).trim() || null,
					sort_order: 0,
				} ),
				method: 'POST',
			} );
			if ( state.editingId === campaignId ) {
				resetCouponSearch();
				await loadAssignments( campaignId );
				setNotice( __( 'Coupon assigned.', 'promoguard-for-woocommerce' ), 'success' );
			}
		} catch ( error ) {
			setCouponError( error.message );
			setAssignmentBusy( false );
		}
	} );
	elements.assignmentRows.addEventListener( 'click', async ( event ) => {
		const trigger = event.target instanceof Element ? event.target.closest( '[data-assignment-id]' ) : null;
		if ( ! trigger || null === state.editingId ) {
			return;
		}
		const couponCode = trigger.dataset.couponCode || '';
		if ( ! window.confirm( sprintf( __( 'Detach coupon %s from this campaign? The WooCommerce coupon will not be deleted.', 'promoguard-for-woocommerce' ), couponCode ) ) ) {
			return;
		}
		const campaignId = state.editingId;
		setAssignmentBusy( true );
		try {
			await request( `/campaigns/${ campaignId }/promotions/${ trigger.dataset.assignmentId }`, { method: 'DELETE' } );
			if ( state.editingId === campaignId ) {
				await loadAssignments( campaignId );
				setNotice( __( 'Coupon detached. The WooCommerce coupon was not changed.', 'promoguard-for-woocommerce' ), 'success' );
			}
		} catch ( error ) {
			setCouponError( error.message );
			setAssignmentBusy( false );
		}
	} );
	elements.toggle.addEventListener( 'click', () => setCreatePanel( elements.panel.hidden ) );
	elements.cancel.addEventListener( 'click', () => setCreatePanel( false ) );
	elements.name.addEventListener( 'input', () => {
		if ( ! state.slugDirty ) {
			elements.slug.value = slugify( elements.name.value );
		}
	} );
	elements.slug.addEventListener( 'input', () => { state.slugDirty = true; } );
	elements.filter.addEventListener( 'change', () => {
		state.page = 1;
		state.status = elements.filter.value;
		loadCampaigns();
	} );
	elements.refresh.addEventListener( 'click', loadCampaigns );
	elements.previous.addEventListener( 'click', () => {
		if ( ! state.loading && state.page > 1 ) {
			state.page -= 1;
			loadCampaigns();
		}
	} );
	elements.next.addEventListener( 'click', () => {
		if ( ! state.loading && state.page < state.pages ) {
			state.page += 1;
			loadCampaigns();
		}
	} );
	elements.form.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		setFormError();
		if ( ! elements.form.reportValidity() ) {
			return;
		}
		const submit = elements.form.querySelector( '[type="submit"]' );
		const formData = new window.FormData( elements.form );
		submit.disabled = true;
		try {
			await request( '/campaigns', {
				body: JSON.stringify( {
					description: String( formData.get( 'description' ) || '' ).trim(),
					name: String( formData.get( 'name' ) || '' ).trim(),
					slug: String( formData.get( 'slug' ) || '' ).trim(),
				} ),
				method: 'POST',
			} );
			await loadCampaignOptions();
			elements.form.reset();
			state.slugDirty = false;
			state.page = 1;
			setCreatePanel( false );
			await loadCampaigns();
			setNotice( __( 'Campaign created.', 'promoguard-for-woocommerce' ), 'success' );
		} catch ( error ) {
			setFormError( error.message );
		} finally {
			submit.disabled = false;
		}
	} );

	loadCampaigns();
	loadCampaignOptions();
}() );
