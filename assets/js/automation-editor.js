/**
 * Automation flow canvas and step drawer editor.
 */
( function () {
	var config = window.nowcrmAutomationEditorConfig || {};
	var labels = config.labels || {};
	var actionLabels = config.actionLabels || {};
	var goalEventLabels = config.goalEventLabels || {};
	var triggerDescriptions = config.triggerDescriptions || {};
	var root = document.getElementById( 'nowcrm-steps' );
	var hidden = document.getElementById( 'nowcrm-steps-json' );
	var template = document.getElementById( 'nowcrm-step-template' );
	var form = document.getElementById( 'nowcrm-automation-form' );

	if ( ! root || ! hidden || ! template || ! form ) {
		return;
	}

	root.classList.add( 'nowcrm-automation--js' );

	var errorBox = document.getElementById( 'nowcrm-automation-error' );
	var saveButton = document.querySelector( '[data-role="save-button"]' );
	var saveState = document.querySelector( '[data-save-state]' );
	var drawer = document.getElementById( 'nowcrm-step-drawer' );
	var drawerBody = drawer ? drawer.querySelector( '[data-role="drawer-body"]' ) : null;
	var drawerTitle = drawer ? drawer.querySelector( '[data-role="drawer-title"]' ) : null;
	var drawerEyebrow = drawer ? drawer.querySelector( '[data-role="drawer-eyebrow"]' ) : null;
	var drawerDelete = drawer ? drawer.querySelector( '[data-drawer-delete]' ) : null;
	var drawerBack = drawer ? drawer.querySelector( '[data-drawer-back]' ) : null;
	var picker = document.getElementById( 'nowcrm-step-picker' );
	var pickerSearch = picker ? picker.querySelector( '[data-picker-search]' ) : null;
	var pickerEmpty = picker ? picker.querySelector( '[data-picker-empty]' ) : null;
	var addButton = document.getElementById( 'nowcrm-add-step' );
	var flowEmpty = document.querySelector( '[data-role="flow-empty"]' );
	var openCard = null;
	var pickerTarget = null;
	var drawerStack = [];
	var dirty = false;
	var saving = false;
	var changeVersion = 0;
	var invalid = false;
	var collectErrors = [];
	var triggerConditionInvalid = false;
	var triggerConditionErrorText = '';

	var strings = config.strings || {};
	var saveFailedText = strings.saveFailed || '';
	var dirtyText = strings.dirty || '';
	var cleanText = strings.clean || '';
	var savingText = strings.saving || '';
	var lateEditText = strings.lateEdit || '';
	var frameLoadingText = strings.frameLoading || '';
	var frameFailedText = strings.frameFailed || '';
	var deleteConfirm = strings.deleteConfirm || '';
	var invalidAlert = strings.invalidAlert || '';
	var missingNameText = strings.missingName || '';
	var integerText = strings.integer || '';
	var integerRangeText = strings.integerRange || '';
	var splitTotalText = strings.splitTotal || '';
	var goalTargetText = strings.goalTarget || '';
	var jsonSwitchText = strings.jsonSwitch || '';
	var visualModeText = strings.visualMode || '';
	var jsonModeText = strings.jsonMode || '';
	var unreachableText = strings.unreachable || '';
	var terminalText = strings.terminal || '';

	var unitSeconds = {
		seconds: 1,
		minutes: 60,
		hours: 3600,
		days: 86400
	};

	var actionGroup = {
		apply_list: 'term',
		remove_list: 'term',
		apply_tag: 'term',
		remove_tag: 'term',
		set_status: 'status',
		apply_company: 'company',
		detach_company: 'company',
		add_to_sequence: 'sequence',
		update_contact: 'update_contact',
		add_note: 'note',
		cancel_sequence: 'cancel_sequence',
		outgoing_webhook: 'webhook',
		create_coupon: 'coupon',
		add_order_note: 'order_note'
	};

	var conditionSchema = {};

	try {
		conditionSchema = JSON.parse( root.getAttribute( 'data-nowcrm-conditions' ) || '{}' );
	} catch ( error ) {
		conditionSchema = {};
	}

	var conditionFields = conditionSchema.fields || {};
	var conditionOperators = conditionSchema.operators || {};
	var conditionProviders = conditionSchema.providers || {};
	var conditionValueless = conditionSchema.valueless || [];
	var conditionTerms = conditionSchema.terms || {};
	var conditionMaxGroups = conditionSchema.maxGroups || 5;
	var conditionMaxRows = conditionSchema.maxRows || 10;

	var triggerGroups = {};

	try {
		triggerGroups = JSON.parse( root.getAttribute( 'data-nowcrm-trigger-groups' ) || '{}' );
	} catch ( triggerGroupsError ) {
		triggerGroups = {};
	}

	var chipData = {};

	try {
		chipData = JSON.parse( root.getAttribute( 'data-nowcrm-chips' ) || '{}' );
	} catch ( chipDataError ) {
		chipData = {};
	}

	form.setAttribute( 'novalidate', 'novalidate' );

	var text = Object.assign( { dotSeparator: ' · ' }, config.text || {} );

	function esc( value ) {
		return String( value === null || value === undefined ? '' : value )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' );
	}

	function showSaveError( message ) {
		if ( ! errorBox ) {
			window.alert( message );
			return;
		}

		var paragraph = errorBox.querySelector( 'p' );

		if ( paragraph ) {
			paragraph.textContent = message;
		}

		errorBox.hidden = false;
		errorBox.setAttribute( 'tabindex', '-1' );

		if ( errorBox.scrollIntoView ) {
			errorBox.scrollIntoView( { block: 'nearest' } );
		}

		errorBox.focus( { preventScroll: true } );
	}

	function markDirty() {
		changeVersion++;

		if ( dirty ) {
			return;
		}

		dirty = true;

		if ( saveState ) {
			saveState.textContent = dirtyText;
			saveState.classList.add( 'is-dirty' );
		}
	}

	function markClean() {
		dirty = false;

		if ( saveState ) {
			saveState.textContent = cleanText;
			saveState.classList.remove( 'is-dirty' );
		}
	}

	function finishSaving() {
		saving = false;

		if ( saveButton ) {
			saveButton.disabled = false;
		}
	}

	function showLateSave( redirect ) {
		if ( ! saveState ) {
			return;
		}

		saveState.textContent = '';
		saveState.appendChild( document.createTextNode( lateEditText + ' ' ) );

		if ( redirect ) {
			var link = document.createElement( 'a' );
			link.href = redirect;
			link.textContent = strings.reload || '';
			saveState.appendChild( link );
		}

		saveState.classList.add( 'is-dirty' );
	}

	function submitLive( formNode, extra ) {
		var requestVersion = changeVersion;
		saving = true;

		if ( saveButton ) {
			saveButton.disabled = true;
		}

		if ( saveState ) {
			saveState.textContent = savingText;
			saveState.classList.remove( 'is-dirty' );
		}

		var data = new window.FormData( formNode );

		Object.keys( extra || {} ).forEach( function ( key ) {
			data.append( key, extra[ key ] );
		} );

		// A hidden input named "action" shadows form.action, so read the
		// attribute instead of the DOM property.
		window.fetch( formNode.getAttribute( 'action' ), {
			method: 'POST',
			body: data,
			credentials: 'same-origin'
		} ).then( function ( response ) {
			return response.text().then( function ( body ) {
				var payload = null;

				try {
					payload = JSON.parse( body );
				} catch ( parseError ) {
					payload = null;
				}

				return { payload: payload };
			} );
		} ).then( function ( result ) {
			if ( result.payload && result.payload.success && result.payload.data && result.payload.data.redirect ) {
				if ( changeVersion !== requestVersion ) {
					finishSaving();
					showLateSave( result.payload.data.redirect );
					return;
				}

				markClean();
				window.location.href = result.payload.data.redirect;
				return;
			}

			var message = result.payload && result.payload.data && result.payload.data.message ? result.payload.data.message : saveFailedText;
			finishSaving();
			showSaveError( message );
		} ).catch( function () {
			finishSaving();
			showSaveError( saveFailedText );
		} );
	}

	function bodyOf( card ) {
		if ( card.nowcrmBody ) {
			return card.nowcrmBody;
		}

		var body = card.querySelector( ':scope > .nowcrm-step-card__body' );

		if ( body ) {
			card.nowcrmBody = body;
		}

		return body;
	}

	function ownsNode( body, node ) {
		var element = node;

		while ( element && element !== body ) {
			if ( element.nodeType === 1 && element.classList && element.classList.contains( 'nowcrm-step-card' ) ) {
				return false;
			}

			element = element.parentElement;
		}

		return element === body;
	}

	function ownNodes( card, selector ) {
		var body = bodyOf( card );

		if ( ! body ) {
			return [];
		}

		return Array.prototype.filter.call( body.querySelectorAll( selector ), function ( node ) {
			return ownsNode( body, node );
		} );
	}

	function ownNode( card, selector ) {
		var nodes = ownNodes( card, selector );

		return nodes.length ? nodes[ 0 ] : null;
	}

	function fieldEl( card, name ) {
		var body = bodyOf( card );

		if ( ! body ) {
			return null;
		}

		var nodes = body.querySelectorAll( '[data-field="' + name + '"]' );

		for ( var index = 0; index < nodes.length; index++ ) {
			if ( ownsNode( body, nodes[ index ] ) ) {
				return nodes[ index ];
			}
		}

		return null;
	}

	function selectedOptions( card, name ) {
		var select = fieldEl( card, name );

		if ( ! select ) {
			select = ownNode( card, '[data-nowcrm-input="' + name + '"]' );
		}

		if ( ! select || ! select.options ) {
			return [];
		}

		return Array.prototype.slice.call( select.options ).filter( function ( option ) {
			return option.selected;
		} );
	}

	function optionText( select ) {
		if ( ! select || select.selectedIndex < 0 || ! select.options[ select.selectedIndex ] ) {
			return '';
		}

		return String( select.options[ select.selectedIndex ].textContent || '' ).replace( /\s+/g, ' ' ).trim();
	}

	function selectedLabels( card, name ) {
		return selectedOptions( card, name ).map( function ( option ) {
			var label = String( option.textContent || '' ).replace( /\s+/g, ' ' ).trim();
			var bits = label.split( '：' );

			return bits.length > 1 ? bits.slice( 1 ).join( '：' ).trim() : label;
		} ).filter( function ( value, index, list ) {
			return value && list.indexOf( value ) === index;
		} );
	}

	function parseLines( value ) {
		var out = {};

		String( value || '' ).split( /\r?\n/ ).forEach( function ( line ) {
			var at = line.indexOf( '=' );

			if ( at <= 0 ) {
				return;
			}

			var key = line.slice( 0, at ).trim();
			var item = line.slice( at + 1 ).trim();

			if ( key ) {
				out[ key ] = item;
			}
		} );

		return out;
	}

	function durationText( seconds ) {
		seconds = Math.max( 0, parseInt( seconds, 10 ) || 0 );

		if ( 0 === seconds ) {
			return '';
		}

		var durationUnits = config.durationUnits || {};
		var units = [ [ durationUnits.day || '', 86400 ], [ durationUnits.hour || '', 3600 ], [ durationUnits.minute || '', 60 ], [ durationUnits.second || '', 1 ] ];
		var parts = [];

		units.forEach( function ( unit ) {
			var value = Math.floor( seconds / unit[ 1 ] );

			if ( value > 0 ) {
				parts.push( value + ' ' + unit[ 0 ] );
				seconds -= value * unit[ 1 ];
			}
		} );

		return parts.join( ' ' );
	}

	function durationFromControls( card, valueName, unitName, hiddenName ) {
		var valueField = fieldEl( card, valueName );
		var unitField = fieldEl( card, unitName );

		if ( valueField && unitField ) {
			var value = parseInt( valueField.value, 10 );

			if ( isNaN( value ) || value < 0 ) {
				value = 0;
			}

			return value * ( unitSeconds[ unitField.value ] || 1 );
		}

		var hiddenField = fieldEl( card, hiddenName );

		return hiddenField ? parseInt( hiddenField.value, 10 ) || 0 : 0;
	}

	function syncDuration( card, valueName, unitName, hiddenName ) {
		var hiddenField = fieldEl( card, hiddenName );
		var valueField = fieldEl( card, valueName );
		var unitField = fieldEl( card, unitName );

		if ( ! hiddenField ) {
			return;
		}

		hiddenField.value = String( durationFromControls( card, valueName, unitName, hiddenName ) );
	}

	function bindDuration( card, valueName, unitName, hiddenName ) {
		var valueField = fieldEl( card, valueName );
		var unitField = fieldEl( card, unitName );

		if ( valueField ) {
			valueField.addEventListener( 'input', function () {
				syncDuration( card, valueName, unitName, hiddenName );
			} );
		}

		if ( unitField ) {
			unitField.addEventListener( 'change', function () {
				syncDuration( card, valueName, unitName, hiddenName );
			} );
		}

		syncDuration( card, valueName, unitName, hiddenName );
	}

	function conditionCounts( card ) {
		var builder = ownNode( card, '[data-role="condition-builder"]' );
		var counts = { groups: 0, rows: 0 };

		if ( ! builder ) {
			return counts;
		}

		Array.prototype.forEach.call( builder.querySelectorAll( '[data-condition-group]' ), function ( group ) {
			var filled = 0;

			Array.prototype.forEach.call( group.querySelectorAll( '[data-condition-row]' ), function ( row ) {
				var select = row.querySelector( '[data-cond="field"]' );

				if ( select && select.value ) {
					filled++;
				}
			} );

			if ( filled > 0 ) {
				counts.groups++;
				counts.rows += filled;
			}
		} );

		return counts;
	}

	function stepSummary( card ) {
		var kindField = fieldEl( card, 'kind' );
		var kind = kindField ? kindField.value : ( card.dataset.kind || 'action' );

		if ( 'action' === kind ) {
			var actionField = fieldEl( card, 'action_key' );
			var key = actionField ? actionField.value : '';
			var label = actionLabels[ key ] || labels.action;
			var group = actionGroup[ key ];
			var detail = '';

			if ( 'term' === group ) {
				detail = selectedLabels( card, 'term_ids' ).join( '、' );
			} else if ( 'status' === group ) {
				detail = selectedLabels( card, 'status' ).join( '、' );
			} else if ( 'sequence' === group ) {
				var sequenceField = fieldEl( card, 'sequence_id' );

				if ( sequenceField && sequenceField.value !== '0' ) {
					detail = optionText( sequenceField );
				}
			} else if ( 'company' === group ) {
				var companyField = fieldEl( card, 'company_id' );

				if ( companyField && companyField.value !== '0' ) {
					detail = optionText( companyField );
				}
			} else if ( 'update_contact' === group ) {
				var contactFields = fieldEl( card, 'contact_fields' );
				detail = Object.keys( parseLines( contactFields ? contactFields.value : '' ) ).length + ' ' + ( text.fields || 'fields' );
			} else if ( 'note' === group ) {
				var noteKind = fieldEl( card, 'note_kind' );
				detail = noteKind ? optionText( noteKind ) : '';
			} else if ( 'cancel_sequence' === group ) {
				var cancelField = fieldEl( card, 'cancel_sequence_id' );

				if ( cancelField && cancelField.value !== '0' ) {
					detail = optionText( cancelField );
				}
			} else if ( 'webhook' === group ) {
				var methodField = fieldEl( card, 'webhook_method' );
				var urlField = fieldEl( card, 'webhook_url' );
				detail = ( methodField ? methodField.value : 'POST' ) + ' ' + ( urlField ? urlField.value : '' );
			} else if ( 'coupon' === group ) {
				var prefixField = fieldEl( card, 'coupon_prefix' );
				var amountField = fieldEl( card, 'coupon_amount' );
				detail = ( prefixField ? prefixField.value : '' ) + ' · ' + ( amountField ? amountField.value : '' );
			} else if ( 'order_note' === group ) {
				var orderNoteField = fieldEl( card, 'order_note' );
				detail = orderNoteField ? orderNoteField.value.slice( 0, 40 ) : '';
			}

			return detail ? label + '：' + detail : label;
		}

		if ( 'wait' === kind ) {
			var seconds = durationFromControls( card, 'delay_value', 'delay_unit', 'delay_seconds' );

			return seconds > 0 ? text.waitPrefix + durationText( seconds ) : text.noWait;
		}

		if ( 'email' === kind ) {
			var subjectField = fieldEl( card, 'subject' );
			var subject = subjectField ? subjectField.value.trim() : '';

			return subject || text.noSubject;
		}

		if ( 'condition' === kind ) {
			var counts = { groups: 0, rows: 0 };

			if ( card.dataset.conditionMode === 'json' ) {
				var summaryJson = fieldEl( card, 'conditions_json' );

				try {
					var summaryPlan = JSON.parse( summaryJson ? summaryJson.value : '' );

					if ( summaryPlan && Array.isArray( summaryPlan.groups ) ) {
						summaryPlan.groups.forEach( function ( group ) {
							if ( Array.isArray( group ) && group.length ) {
								counts.groups++;
								counts.rows += group.length;
							}
						} );
					}
				} catch ( summaryError ) {
					counts = { groups: 0, rows: 0 };
				}
			} else {
				counts = conditionCounts( card );
			}

			return counts.groups + ' ' + text.groups + text.dotSeparator + counts.rows + ' ' + text.conditions;
		}

		if ( 'split' === kind ) {
			var weightA = fieldEl( card, 'weight_a' );
			var weightB = fieldEl( card, 'weight_b' );

			return 'A ' + ( weightA ? weightA.value : '0' ) + '% / B ' + ( weightB ? weightB.value : '0' ) + '%';
		}

		if ( 'goal' === kind ) {
			var eventField = fieldEl( card, 'goal_event' );
			var eventKey = eventField ? eventField.value : '';
			var parts = [ goalEventLabels[ eventKey ] || eventKey ];
			var targets = eventKey === 'status_changed'
				? selectedLabels( card, 'goal_statuses' )
				: selectedLabels( card, 'goal_term_ids' );

			if ( targets.length ) {
				parts.push( targets.join( '、' ) );
			}

			var modeField = fieldEl( card, 'goal_mode' );
			var goalOptional = modeField && modeField.value === 'optional';
			parts.push( goalOptional ? text.optional : text.required );

			if ( ! goalOptional ) {
				var timeout = durationFromControls( card, 'goal_timeout_value', 'goal_timeout_unit', 'goal_timeout' );

				if ( timeout > 0 ) {
					parts.push( text.timeout + durationText( timeout ) );
				}
			}

			return parts.join( text.dotSeparator );
		}

		if ( 'end' === kind ) {
			return text.flowEnd;
		}

		return labels[ kind ] || kind;
	}

	function refreshSummary( card ) {
		var title = card.querySelector( '[data-role="step-title"]' );

		if ( title ) {
			title.textContent = stepSummary( card );
		}

		if ( openCard === card ) {
			updateDrawerHead( card );
		}
	}

	function updateDrawerHead( card ) {
		var kindField = fieldEl( card, 'kind' );
		var kind = kindField ? kindField.value : ( card.dataset.kind || 'action' );

		if ( drawerEyebrow ) {
			drawerEyebrow.textContent = labels[ kind ] || kind;
		}

		if ( drawerTitle ) {
			var title = card.querySelector( '[data-role="step-title"]' );
			drawerTitle.textContent = title ? title.textContent : ( labels[ kind ] || kind );
		}
	}

	function setStepFlag( card, message ) {
		var flag = card.querySelector( ':scope > .nowcrm-step-card__head [data-role="step-flag"]' );

		if ( ! flag ) {
			return;
		}

		flag.textContent = message || '';
		flag.hidden = ! message;
	}

	function refreshList( list ) {
		if ( ! list ) {
			return;
		}

		var ended = false;
		var cards = Array.prototype.filter.call( list.children, function ( child ) {
			return child.classList && child.classList.contains( 'nowcrm-step-card' );
		} );

		cards.forEach( function ( card, index ) {
			var kindField = fieldEl( card, 'kind' );
			var kind = kindField ? kindField.value : ( card.dataset.kind || 'action' );

			card.classList.toggle( 'is-unreachable', ended );
			setStepFlag( card, ended ? unreachableText : '' );

			if ( kind === 'end' ) {
				if ( ! ended && index < cards.length - 1 ) {
					setStepFlag( card, terminalText );
				}

				ended = true;
			}
		} );

		if ( list === root ) {
			root.classList.toggle( 'nowcrm-automation__flow--empty', cards.length === 0 );

			if ( flowEmpty ) {
				flowEmpty.hidden = cards.length !== 0;
			}
		}
	}

	function refreshAllLists() {
		refreshList( root );
		root.querySelectorAll( '.nowcrm-step-list' ).forEach( function ( list ) {
			refreshList( list );
		} );
	}

	function triggerSelect() {
		return document.querySelector( '[data-testid="automation-trigger"]' );
	}

	function activeTriggerGroups() {
		var select = triggerSelect();

		return select ? ( triggerGroups[ select.value ] || [] ) : [];
	}

	function syncTriggerGroups() {
		var groups = activeTriggerGroups();
		var any = false;

		document.querySelectorAll( '[data-trigger-group]' ).forEach( function ( group ) {
			var on = groups.indexOf( group.getAttribute( 'data-trigger-group' ) ) >= 0;
			group.hidden = ! on;

			if ( on ) {
				any = true;
			}

			group.querySelectorAll( 'input, select, textarea' ).forEach( function ( control ) {
				control.disabled = ! on;
			} );
		} );

		var empty = document.querySelector( '[data-role="trigger-filters-empty"]' );

		if ( empty ) {
			empty.hidden = any;
		}
	}

	function selectedControlValues( name ) {
		var field = form.querySelector( '[name="' + name + '"]' );

		if ( ! field || ! field.options ) {
			return [];
		}

		return Array.prototype.slice.call( field.options ).filter( function ( option ) {
			return option.selected;
		} ).map( function ( option ) {
			return option.value;
		} );
	}

	function renderTriggerChips() {
		var container = document.querySelector( '[data-role="trigger-chips"]' );

		if ( ! container ) {
			return;
		}

		var groups = activeTriggerGroups();
		var chips = [];
		var statuses = chipData.statuses || {};
		var terms = chipData.terms || {};
		var termTypes = chipData.termTypes || {};

		if ( groups.indexOf( 'statuses' ) >= 0 ) {
			selectedControlValues( 'trigger_statuses[]' ).forEach( function ( value ) {
				if ( statuses[ value ] ) {
					chips.push( statuses[ value ] );
				}
			} );
		}

		if ( groups.indexOf( 'terms' ) >= 0 ) {
			selectedControlValues( 'trigger_term_ids[]' ).forEach( function ( value ) {
				if ( terms[ value ] ) {
					chips.push( terms[ value ] );
				}
			} );

			selectedControlValues( 'trigger_term_types[]' ).forEach( function ( value ) {
				if ( termTypes[ value ] ) {
					chips.push( termTypes[ value ] );
				}
			} );
		}

		if ( groups.indexOf( 'sources' ) >= 0 ) {
			var sources = form.querySelector( '[name="trigger_sources"]' );

			if ( sources ) {
				sources.value.split( ',' ).forEach( function ( source ) {
					var value = source.trim();

					if ( value ) {
						chips.push( value );
					}
				} );
			}
		}

		var runOnce = form.querySelector( '[name="run_once"]' );
		var forceRun = form.querySelector( '[name="force_run"]' );
		chips.push( runOnce && runOnce.checked ? chipData.runOnce : chipData.reentry );

		if ( forceRun && forceRun.checked ) {
			chips.push( chipData.forceRun );
		}

		chips = chips.filter( function ( chip, index, list ) {
			return chip && list.indexOf( chip ) === index;
		} );

		container.textContent = '';
		container.hidden = chips.length === 0;
		chips.forEach( function ( chip ) {
			var span = document.createElement( 'span' );
			span.className = 'nowcrm-automation__chip';
			span.textContent = chip;
			container.appendChild( span );
		} );
	}

	function refreshTriggerSummary() {
		var select = triggerSelect();
		var description = document.querySelector( '[data-role="trigger-description"]' );
		var label = document.querySelector( '[data-role="trigger-label"]' );

		if ( ! select ) {
			return;
		}

		if ( description ) {
			description.textContent = triggerDescriptions[ select.value ] || '';
		}

		if ( label ) {
			var option = select.options[ select.selectedIndex ];
			label.textContent = option ? option.textContent.trim() : select.value;
		}

		syncTriggerGroups();
		renderTriggerChips();
	}

	function setDrawerOpen( open ) {
		if ( ! drawer ) {
			return;
		}

		if ( open ) {
			if ( typeof drawer.showModal === 'function' ) {
				if ( ! drawer.open ) {
					drawer.showModal();
				}
			} else {
				drawer.setAttribute( 'open', 'open' );
			}

			document.body.classList.add( 'nowcrm-automation-drawer-open' );
			return;
		}

		if ( typeof drawer.close === 'function' ) {
			if ( drawer.open ) {
				drawer.close();
			}
		} else {
			drawer.removeAttribute( 'open' );
		}

		document.body.classList.remove( 'nowcrm-automation-drawer-open' );
	}

	function emailFrameBridge( card ) {
		var body = bodyOf( card );
		var frame = body ? body.querySelector( '[data-workflow-frame]' ) : null;

		if ( ! frame ) {
			return null;
		}

		try {
			return frame.contentWindow && frame.contentWindow.nowcrmEditorBridge ? frame.contentWindow.nowcrmEditorBridge : null;
		} catch ( error ) {
			return null;
		}
	}

	function emailFrameStatus( card, message, isError ) {
		var body = bodyOf( card );
		var node = body ? body.querySelector( '[data-workflow-frame-status]' ) : null;

		if ( ! node ) {
			return;
		}

		node.textContent = message || '';
		node.classList.toggle( 'is-error', !! isError );
	}

	function seedEmailFrame( card ) {
		var bridge = emailFrameBridge( card );
		var body = bodyOf( card );
		var area = body ? body.querySelector( '[data-workflow-field="content"]' ) : null;

		if ( ! bridge || ! bridge.isReady() || ! area || typeof bridge.replaceBlocks !== 'function' ) {
			emailFrameStatus( card, frameFailedText, true );
			return false;
		}

		var result = bridge.replaceBlocks( area.value );

		if ( ! result || ! result.ready ) {
			emailFrameStatus( card, frameFailedText, true );
			return false;
		}

		card.nowcrmEmailSeed = typeof result.blocks === 'string' ? result.blocks : area.value;
		emailFrameStatus( card, '' );

		return true;
	}

	function syncEmailFrame( card ) {
		var bridge = emailFrameBridge( card );
		var body = bodyOf( card );
		var area = body ? body.querySelector( '[data-workflow-field="content"]' ) : null;

		if ( ! bridge || ! bridge.isReady() || ! area ) {
			return false;
		}

		var value = bridge.blocks();

		if ( typeof value !== 'string' ) {
			return false;
		}

		if ( bridge.isDirty ? bridge.isDirty() : value !== card.nowcrmEmailSeed ) {
			area.value = value;
		}

		return true;
	}

	function mountEmailFrame( card ) {
		var body = bodyOf( card );
		var host = body ? body.querySelector( '[data-workflow-frame-host]' ) : null;

		if ( ! host || host.querySelector( 'iframe' ) ) {
			return;
		}

		var url = host.getAttribute( 'data-workflow-frame-url' );

		if ( ! url ) {
			emailFrameStatus( card, frameFailedText, true );
			return;
		}

		emailFrameStatus( card, frameLoadingText, false );

		var frame = document.createElement( 'iframe' );
		frame.className = 'nowcrm-template-frame';
		frame.setAttribute( 'data-workflow-frame', '' );
		frame.title = strings.frameTitle || '';
		frame.src = url;
		host.appendChild( frame );

		var deadline = Date.now() + 25000;

		( function waitForFrame() {
			if ( ! frame.isConnected ) {
				return;
			}

			var bridge = emailFrameBridge( card );

			if ( bridge && bridge.isReady() ) {
				seedEmailFrame( card );
				return;
			}

			if ( Date.now() > deadline ) {
				emailFrameStatus( card, frameFailedText, true );
				return;
			}

			window.setTimeout( waitForFrame, 250 );
		}() );
	}

	function returnBodyToCard( card ) {
		var body = bodyOf( card );

		if ( body && drawerBody && body.parentElement === drawerBody ) {
			card.appendChild( body );
			card.nowcrmBody = body;
		}
	}

	function setExpanded( card, expanded ) {
		var summaryButton = card.querySelector( ':scope > .nowcrm-step-card__head [data-action="edit"]' );

		if ( summaryButton ) {
			summaryButton.setAttribute( 'aria-expanded', expanded ? 'true' : 'false' );
		}
	}

	function summaryOf( card ) {
		return card.querySelector( ':scope > .nowcrm-step-card__head [data-action="edit"]' );
	}

	function openDrawer( card ) {
		if ( ! drawer || ! drawerBody || ! card ) {
			return;
		}

		var body = bodyOf( card );

		if ( ! body ) {
			return;
		}

		var active = document.activeElement;

		if ( openCard && openCard !== card ) {
			var opener = active && active.closest && active.closest( '.nowcrm-step-card' ) === openCard ? active : null;
			returnBodyToCard( openCard );
			openCard.classList.remove( 'is-editing' );
			setExpanded( openCard, false );
			drawerStack.push( openCard );
			card.__nowcrmOpener = opener;
		} else if ( ! openCard ) {
			card.__nowcrmOpener = active && active.closest ? active : null;
		}

		drawerBody.innerHTML = '';
		drawerBody.appendChild( body );
		openCard = card;

		if ( 'email' === ( card.dataset.kind || '' ) ) {
			var modeField = fieldEl( card, 'mode' );

			if ( modeField && 'blocks' === modeField.value ) {
				mountEmailFrame( card );
			}
		}

		setDrawerOpen( true );
		card.classList.add( 'is-editing' );
		setExpanded( card, true );
		updateDrawerHead( card );

		if ( drawerBack ) {
			drawerBack.hidden = drawerStack.length === 0;
		}

		var focusable = drawerBody.querySelector( 'input:not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])' );

		if ( focusable ) {
			focusable.focus( { preventScroll: true } );
		}
	}

	function detachOpenCard() {
		var card = openCard;

		if ( ! card ) {
			return null;
		}

		returnBodyToCard( card );
		card.classList.remove( 'is-editing' );
		setExpanded( card, false );
		openCard = null;

		if ( drawerBody ) {
			drawerBody.innerHTML = '';
		}

		return card;
	}

	function closeDrawer( returnBody, focusCard ) {
		var card = openCard;

		if ( returnBody === false && card ) {
			var body = bodyOf( card );

			if ( body && body.parentElement ) {
				body.parentElement.removeChild( body );
			}

			card.nowcrmBody = null;
			card.classList.remove( 'is-editing' );
			setExpanded( card, false );
			openCard = null;
		} else {
			card = detachOpenCard();
		}

		drawerStack = [];
		setDrawerOpen( false );

		if ( drawerBack ) {
			drawerBack.hidden = true;
		}

		if ( ! card ) {
			return;
		}

		if ( focusCard !== false ) {
			var opener = card.__nowcrmOpener;
			var summary = summaryOf( card );

			if ( opener && ! opener.disabled && opener.offsetParent !== null ) {
				opener.focus( { preventScroll: true } );
			} else if ( summary ) {
				summary.focus( { preventScroll: true } );
			}
		}

		if ( returnBody !== false ) {
			refreshSummary( card );
		}
	}

	function drawerBackStep() {
		if ( ! openCard || ! drawerStack.length ) {
			return;
		}

		var opener = openCard.__nowcrmOpener;
		detachOpenCard();

		var previous = drawerStack.pop();
		openCard = null;
		openDrawer( previous );

		if ( drawerBack ) {
			drawerBack.hidden = drawerStack.length === 0;
		}

		if ( opener && document.contains( opener ) && opener.offsetParent !== null ) {
			opener.focus( { preventScroll: true } );
		}
	}

	function filterPicker( query ) {
		if ( ! picker ) {
			return;
		}

		query = String( query || '' ).trim().toLowerCase();
		var visible = 0;

		picker.querySelectorAll( '[data-picker-group]' ).forEach( function ( group ) {
			var groupVisible = 0;

			group.querySelectorAll( '[data-picker-kind]' ).forEach( function ( card ) {
				var haystack = ( card.getAttribute( 'data-picker-text' ) || card.textContent || '' ).toLowerCase();
				var match = ! query || haystack.indexOf( query ) >= 0;
				card.hidden = ! match;

				if ( match ) {
					groupVisible++;
				}
			} );

			group.hidden = groupVisible === 0;
			visible += groupVisible;
		} );

		if ( pickerEmpty ) {
			pickerEmpty.hidden = visible !== 0;
		}
	}

	function openPicker( target ) {
		if ( ! picker ) {
			return;
		}

		pickerTarget = target || { list: root, after: null };

		if ( pickerSearch ) {
			pickerSearch.value = '';
		}

		filterPicker( '' );

		if ( typeof picker.showModal === 'function' ) {
			if ( ! picker.open ) {
				picker.showModal();
			}
		} else {
			picker.setAttribute( 'open', 'open' );
		}

		window.setTimeout( function () {
			if ( pickerSearch ) {
				pickerSearch.focus( { preventScroll: true } );
			}
		}, 0 );
	}

	function closePicker() {
		if ( ! picker ) {
			return;
		}

		if ( typeof picker.close === 'function' ) {
			if ( picker.open ) {
				picker.close();
			}
		} else {
			picker.removeAttribute( 'open' );
		}

		pickerTarget = null;
	}

	function firstEndCard( list ) {
		var children = Array.prototype.slice.call( list.children );

		for ( var index = 0; index < children.length; index++ ) {
			var child = children[ index ];

			if ( child.classList && child.classList.contains( 'nowcrm-step-card' ) && child.dataset.kind === 'end' ) {
				return child;
			}
		}

		return null;
	}

	function add( target, kind ) {
		target = target || { list: root, after: null };

		var list = target.list || root;
		var card = template.content.firstElementChild.cloneNode( true );
		card.querySelector( '[data-field="kind"]' ).value = kind;
		card.dataset.kind = kind;

		if ( target.after && target.after.parentElement === list ) {
			list.insertBefore( card, target.after.nextSibling );
		} else {
			var endCard = firstEndCard( list );

			if ( endCard ) {
				list.insertBefore( card, endCard );
			} else {
				list.appendChild( card );
			}
		}

		bind( card );
		refreshSummary( card );
		refreshAllLists();
		markDirty();
		openDrawer( card );
	}

	function ensureDrawerClearOfRemoved( card ) {
		if ( openCard && ( openCard === card || card.contains( openCard ) || openCard.contains( card ) || ! root.contains( openCard ) ) ) {
			closeDrawer( true, false );
		}
	}

	function fieldDefinition( key ) {
		return conditionFields[ key ] || null;
	}

	function allowedOperators( definition ) {
		if ( definition && definition.ops && definition.ops.length ) {
			return definition.ops;
		}

		return Object.keys( conditionOperators );
	}

	function valueOptions( definition ) {
		if ( ! definition ) {
			return {};
		}

		if ( definition.type === 'terms' ) {
			return conditionTerms[ definition.term_type ] || {};
		}

		return definition.options || {};
	}

	function isOptionType( definition ) {
		return !! definition && [ 'select', 'terms', 'custom_select', 'custom_multi' ].indexOf( definition.type ) >= 0;
	}

	function fieldSelectHtml( key ) {
		var html = '<select data-cond="field"><option value="">' + esc( text.chooseField ) + '</option>';
		var byProvider = {};
		var order = [];

		Object.keys( conditionFields ).forEach( function ( fieldKey ) {
			var definition = conditionFields[ fieldKey ];
			var provider = definition.provider || '';

			if ( ! byProvider[ provider ] ) {
				byProvider[ provider ] = [];
				order.push( provider );
			}

			byProvider[ provider ].push( '<option value="' + esc( fieldKey ) + '"' + ( fieldKey === key ? ' selected' : '' ) + '>' + esc( definition.label ) + '</option>' );
		} );

		order.forEach( function ( provider ) {
			html += '<optgroup label="' + esc( conditionProviders[ provider ] || provider ) + '">' + byProvider[ provider ].join( '' ) + '</optgroup>';
		} );

		return html + '</select>';
	}

	function valueControlHtml( definition, value ) {
		var selected = Array.isArray( value ) ? value : ( value === '' || value === null || value === undefined ? [] : [ String( value ) ] );
		var type = definition ? definition.type : 'text';

		if ( type === 'number' || type === 'custom_number' ) {
			return '<input type="number" step="any" data-cond="value" value="' + esc( selected[0] || '' ) + '" />';
		}

		if ( type === 'date' || type === 'custom_date' ) {
			return '<input type="text" data-cond="value" value="' + esc( selected[0] || '' ) + '" placeholder="' + esc( text.dateHint ) + '" />';
		}

		if ( definition && definition.lookup ) {
			var field = definition.provider + '.' + definition.field;
			var html = '<div class="nowcrm-lookup" data-nowcrm-lookup data-field="' + esc( field ) + '">';
			html += '<select multiple size="4" data-cond="value">';

			selected.forEach( function ( value ) {
				html += '<option value="' + esc( value ) + '" selected="selected">' + esc( value ) + '</option>';
			} );

			html += '</select>';
			html += '<input type="search" data-nowcrm-lookup-search placeholder="' + esc( text.lookupSearch || '' ) + '" />';
			html += '<p class="description" data-nowcrm-lookup-status role="status"></p>';
			html += '</div>';

			return html;
		}

		if ( ! isOptionType( definition ) ) {
			return '<input type="text" data-cond="value" value="' + esc( selected[0] || '' ) + '" />';
		}

		var options = valueOptions( definition );
		var html = '<select multiple size="4" data-cond="value">';

		Object.keys( options ).forEach( function ( optionValue ) {
			html += '<option value="' + esc( optionValue ) + '"' + ( selected.indexOf( optionValue ) >= 0 ? ' selected' : '' ) + '>' + esc( options[ optionValue ] ) + '</option>';
		} );

		return html + '</select>';
	}

	function syncConditionRow( row, operator, value ) {
		var key = row.querySelector( '[data-cond="field"]' ).value;
		var definition = fieldDefinition( key );
		var allowed = allowedOperators( definition );
		var operatorSelect = row.querySelector( '[data-cond="operator"]' );
		var current = operator && allowed.indexOf( operator ) >= 0 ? operator : operatorSelect.value;

		if ( allowed.indexOf( current ) < 0 ) {
			current = allowed[0] || '';
		}

		operatorSelect.innerHTML = allowed.map( function ( op ) {
			return '<option value="' + esc( op ) + '">' + esc( conditionOperators[ op ] || op ) + '</option>';
		} ).join( '' );
		operatorSelect.value = current;

		var valueWrap = row.querySelector( '[data-cond="value-wrap"]' );
		valueWrap.innerHTML = valueControlHtml( definition, value === undefined ? '' : value );

		if ( window.nowcrmFilterLookup ) {
			window.nowcrmFilterLookup.enhance( valueWrap );
		}

		var control = row.querySelector( '[data-cond="value"]' );

		if ( control ) {
			control.disabled = conditionValueless.indexOf( operatorSelect.value ) >= 0;
		}
	}

	function makeConditionRow( key, operator, value ) {
		var row = document.createElement( 'div' );
		row.className = 'nowcrm-condition-row';
		row.setAttribute( 'data-condition-row', '' );
		row.innerHTML = '<label><span>' + esc( text.field ) + '</span>' + fieldSelectHtml( key || '' ) + '</label>'
			+ '<label><span>' + esc( text.operator ) + '</span><select data-cond="operator"></select></label>'
			+ '<label><span>' + esc( text.value ) + '</span><span data-cond="value-wrap"></span></label>'
			+ '<button type="button" class="button-link" data-action="remove-condition">' + esc( text.remove ) + '</button>';
		syncConditionRow( row, operator || '', value );

		return row;
	}

	function makeConditionGroup( rows ) {
		var group = document.createElement( 'fieldset' );
		group.className = 'nowcrm-condition-group';
		group.setAttribute( 'data-condition-group', '' );
		group.innerHTML = '<legend></legend>';
		var list = Array.isArray( rows ) && rows.length ? rows.slice() : [ null ];

		list.forEach( function ( row ) {
			var key = row && row.provider && row.field ? row.provider + '.' + row.field : '';

			group.appendChild( makeConditionRow( key, row ? row.operator : '', row ? row.value : '' ) );
		} );

		var addRow = document.createElement( 'button' );
		addRow.type = 'button';
		addRow.className = 'button-link';
		addRow.setAttribute( 'data-action', 'add-condition' );
		addRow.textContent = text.addRow;
		group.appendChild( addRow );

		return group;
	}

	function makeOrSeparator() {
		var separator = document.createElement( 'div' );
		separator.className = 'nowcrm-condition-or';
		separator.setAttribute( 'data-condition-or', '' );
		separator.setAttribute( 'aria-hidden', 'true' );
		separator.textContent = text.or;

		return separator;
	}

	function reindexConditionGroups( builder ) {
		var index = 0;

		Array.prototype.forEach.call( builder.querySelectorAll( '[data-condition-group]' ), function ( group ) {
			var legend = group.querySelector( 'legend' );

			if ( legend ) {
				legend.textContent = text.group.replace( '%d', String( index + 1 ) );
			}

			index++;
		} );

		var addGroup = builder.querySelector( '[data-action="add-group"]' );

		if ( addGroup ) {
			addGroup.hidden = builder.querySelectorAll( '[data-condition-group]' ).length >= conditionMaxGroups;
		}
	}

	function renderConditionPlan( builder, plan ) {
		builder.innerHTML = '';

		var groups = plan && plan.groups && plan.groups.length ? plan.groups : [ [] ];

		groups.slice( 0, conditionMaxGroups ).forEach( function ( rows, index ) {
			if ( index > 0 ) {
				builder.appendChild( makeOrSeparator() );
			}

			builder.appendChild( makeConditionGroup( rows ) );
		} );

		var addGroup = document.createElement( 'button' );
		addGroup.type = 'button';
		addGroup.className = 'button';
		addGroup.setAttribute( 'data-action', 'add-group' );
		addGroup.textContent = text.addGroup;
		builder.appendChild( addGroup );
		reindexConditionGroups( builder );
	}

	function conditionPlanFromBuilder( builder, allowEmpty ) {
		var groups = [];
		var incomplete = false;

		if ( ! builder ) {
			return { plan: null, error: text.empty };
		}

		Array.prototype.forEach.call( builder.querySelectorAll( '[data-condition-group]' ), function ( group ) {
			var rows = [];

			Array.prototype.forEach.call( group.querySelectorAll( '[data-condition-row]' ), function ( row ) {
				var key = row.querySelector( '[data-cond="field"]' ).value;
				var operatorSelect = row.querySelector( '[data-cond="operator"]' );
				var operator = operatorSelect.value;
				var definition = fieldDefinition( key );
				var control = row.querySelector( '[data-cond="value"]' );
				var value = '';
				var bad = false;

				if ( ! key ) {
					row.classList.remove( 'nowcrm-condition-row--invalid' );
					return;
				}

				if ( ! definition || ! operator || allowedOperators( definition ).indexOf( operator ) < 0 ) {
					bad = true;
				} else if ( conditionValueless.indexOf( operator ) >= 0 ) {
					value = '';
				} else if ( control && control.multiple ) {
					value = Array.prototype.slice.call( control.options ).filter( function ( option ) {
						return option.selected;
					} ).map( function ( option ) {
						return option.value;
					} ).filter( Boolean );

					bad = ! value.length;
				} else {
					value = control ? control.value.trim() : '';
					bad = '' === value;
				}

				row.classList.toggle( 'nowcrm-condition-row--invalid', bad );

				if ( bad ) {
					incomplete = true;
					return;
				}

				rows.push( {
					provider: definition.provider,
					field: definition.field,
					operator: operator,
					value: value
				} );
			} );

			if ( rows.length ) {
				groups.push( rows );
			}
		} );

		if ( incomplete ) {
			return { plan: null, error: text.incomplete };
		}

		if ( ! groups.length ) {
			return allowEmpty
				? { plan: { version: 1, groups: [] }, error: '' }
				: { plan: null, error: text.empty };
		}

		return { plan: { version: 1, groups: groups }, error: '' };
	}

	function conditionPlan( card ) {
		return conditionPlanFromBuilder( ownNode( card, '[data-role="condition-builder"]' ), false );
	}

	function showConditionError( scope, message ) {
		var errorField = scope ? scope.querySelector( '[data-role="condition-error"], [data-role="trigger-condition-error"]' ) : null;

		if ( errorField ) {
			errorField.textContent = message || '';
			errorField.hidden = ! message;
		}

		if ( scope && scope.classList ) {
			scope.classList.toggle( 'nowcrm-step-card--invalid', !! message && scope.classList.contains( 'nowcrm-step-card' ) );
		}
	}

	function setConditionMode( card, mode ) {
		var isJson = mode === 'json';
		var builder = ownNode( card, '[data-role="condition-builder"]' );
		var applyButton = ownNode( card, '[data-action="apply-condition-json"]' );
		var label = ownNode( card, '[data-role="condition-mode"]' );

		card.dataset.conditionMode = isJson ? 'json' : 'visual';

		if ( builder ) {
			builder.classList.toggle( 'is-disabled', isJson );
			builder.querySelectorAll( 'input, select, textarea, button' ).forEach( function ( control ) {
				control.disabled = isJson;
			} );
		}

		if ( applyButton ) {
			applyButton.hidden = ! isJson;
		}

		if ( label ) {
			label.textContent = isJson ? jsonModeText : visualModeText;
			label.classList.toggle( 'is-json', isJson );
		}
	}

	function planFromJson( raw ) {
		raw = String( raw || '' ).trim();

		if ( '' === raw ) {
			return { plan: null, error: text.empty };
		}

		var parsed = null;

		try {
			parsed = JSON.parse( raw );
		} catch ( parseError ) {
			return { plan: null, error: text.badJson };
		}

		if ( ! parsed || typeof parsed !== 'object' || ! Array.isArray( parsed.groups ) || ! parsed.groups.length ) {
			return { plan: null, error: text.empty };
		}

		if ( parsed.groups.length > conditionMaxGroups ) {
			return { plan: null, error: text.unsupported };
		}

		for ( var groupIndex = 0; groupIndex < parsed.groups.length; groupIndex++ ) {
			var group = parsed.groups[ groupIndex ];

			if ( ! Array.isArray( group ) || ! group.length || group.length > conditionMaxRows ) {
				return { plan: null, error: text.unsupported };
			}

			for ( var rowIndex = 0; rowIndex < group.length; rowIndex++ ) {
				var row = group[ rowIndex ];
				var key = row && row.provider && row.field ? row.provider + '.' + row.field : '';
				var definition = fieldDefinition( key );

				if ( ! definition || allowedOperators( definition ).indexOf( row.operator ) < 0 ) {
					return { plan: null, error: text.unsupported };
				}

				if ( conditionValueless.indexOf( row.operator ) >= 0 ) {
					continue;
				}

				var value = row.value;
				var values = Array.isArray( value ) ? value : ( value === '' || value === null || value === undefined ? [] : [ String( value ) ] );

				if ( ! values.length ) {
					return { plan: null, error: text.unsupported };
				}

				if ( isOptionType( definition ) && ! definition.lookup ) {
					var options = valueOptions( definition );

					for ( var valueIndex = 0; valueIndex < values.length; valueIndex++ ) {
						if ( ! Object.prototype.hasOwnProperty.call( options, String( values[ valueIndex ] ) ) ) {
							return { plan: null, error: text.unsupported };
						}
					}
				}
			}
		}

		return { plan: parsed, error: '' };
	}

	function syncConditionTransport( card ) {
		if ( card.dataset.conditionMode === 'json' ) {
			return;
		}

		var hiddenField = fieldEl( card, 'conditions_plan' );
		var jsonField = fieldEl( card, 'conditions_json' );
		var result = conditionPlan( card );

		if ( hiddenField ) {
			hiddenField.value = result.error ? '' : JSON.stringify( result.plan );
		}

		if ( jsonField && ! result.error ) {
			jsonField.value = JSON.stringify( result.plan, null, 2 );
		}

		showConditionError( card, result.error );
	}

	function bindConditionBuilderControls( builder, isLocked, onChange ) {
		builder.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-action]' );

			if ( ! button || ! builder.contains( button ) || isLocked() ) {
				return;
			}

			var changed = false;

			if ( button.dataset.action === 'add-condition' ) {
				var group = button.closest( '[data-condition-group]' );
				var rows = group ? group.querySelectorAll( '[data-condition-row]' ).length : 0;

				if ( group && rows < conditionMaxRows ) {
					group.insertBefore( makeConditionRow( '', '', '' ), button );
					changed = true;
				}
			} else if ( button.dataset.action === 'add-group' ) {
				if ( builder.querySelectorAll( '[data-condition-group]' ).length < conditionMaxGroups ) {
					builder.insertBefore( makeOrSeparator(), button );
					builder.insertBefore( makeConditionGroup( [] ), button );
					reindexConditionGroups( builder );
					changed = true;
				}
			} else if ( button.dataset.action === 'remove-condition' ) {
				var row = button.closest( '[data-condition-row]' );

				if ( row ) {
					row.parentElement.removeChild( row );
					changed = true;
				}
			}

			if ( changed ) {
				onChange();
			}
		} );

		builder.addEventListener( 'change', function ( event ) {
			if ( isLocked() ) {
				return;
			}

			var row = event.target.closest( '[data-condition-row]' );

			if ( ! row ) {
				return;
			}

			if ( event.target.getAttribute( 'data-cond' ) === 'field' ) {
				var key = event.target.value;
				var definition = fieldDefinition( key );
				var allowed = allowedOperators( definition );

				syncConditionRow( row, allowed[0] || '', '' );
			} else if ( event.target.getAttribute( 'data-cond' ) === 'operator' ) {
				var control = row.querySelector( '[data-cond="value"]' );

				if ( control ) {
					control.disabled = conditionValueless.indexOf( event.target.value ) >= 0;
				}
			}

			onChange();
		} );
	}

	function ensureConditionBuilder( card ) {
		var builder = ownNode( card, '[data-role="condition-builder"]' );

		if ( ! builder || builder.dataset.ready === '1' ) {
			return;
		}

		var hiddenField = fieldEl( card, 'conditions_plan' );
		var jsonField = fieldEl( card, 'conditions_json' );
		var stored = hiddenField ? hiddenField.value : '';
		var parsed = planFromJson( stored );

		if ( stored && parsed.error ) {
			renderConditionPlan( builder, null );
			setConditionMode( card, 'json' );
			showConditionError( card, text.unsupported );
		} else {
			renderConditionPlan( builder, parsed.plan );
			setConditionMode( card, 'visual' );
		}

		builder.dataset.ready = '1';

		bindConditionBuilderControls(
			builder,
			function () {
				return card.dataset.conditionMode === 'json';
			},
			function () {
				syncConditionTransport( card );
				markDirty();
				refreshSummary( card );
			}
		);

		if ( jsonField ) {
			jsonField.addEventListener( 'input', function () {
				setConditionMode( card, 'json' );

				var raw = jsonField.value.trim();
				var error = '';

				if ( '' === raw ) {
					error = text.empty;
				} else {
					try {
						var parsedJson = JSON.parse( raw );

						if ( ! parsedJson || typeof parsedJson !== 'object' ) {
							error = text.badJson;
						}
					} catch ( jsonError ) {
						error = text.badJson;
					}
				}

				showConditionError( card, error );
				refreshSummary( card );
			} );
		}

		var applyButton = ownNode( card, '[data-action="apply-condition-json"]' );

		if ( applyButton ) {
			applyButton.addEventListener( 'click', function () {
				var result = planFromJson( jsonField ? jsonField.value : '' );

				if ( result.error ) {
					showConditionError( card, result.error );
					return;
				}

				renderConditionPlan( builder, result.plan );
				setConditionMode( card, 'visual' );
				syncConditionTransport( card );
				markDirty();
				refreshSummary( card );
			} );
		}
	}

	function bindTriggerConditionBuilder() {
		var builder = document.querySelector( '[data-role="trigger-condition-builder"]' );

		if ( ! builder || builder.dataset.ready === '1' ) {
			return;
		}

		var jsonField = document.querySelector( '[data-role="trigger-conditions-json"]' );
		var scope = builder.closest( '[data-trigger-group="conditions"]' ) || builder.parentElement;
		var stored = jsonField ? jsonField.value.trim() : '';
		var parsed = stored ? planFromJson( stored ) : { plan: null, error: '' };

		if ( stored && parsed.error ) {
			triggerConditionInvalid = true;
			triggerConditionErrorText = parsed.error;
			renderConditionPlan( builder, null );
			showConditionError( scope, parsed.error );
		} else {
			triggerConditionInvalid = false;
			triggerConditionErrorText = '';
			renderConditionPlan( builder, parsed.plan );
			showConditionError( scope, '' );
		}

		builder.dataset.ready = '1';

		bindConditionBuilderControls(
			builder,
			function () {
				return false;
			},
			function () {
				var result = conditionPlanFromBuilder( builder, true );
				var hasRows = ! ! ( result.plan && result.plan.groups && result.plan.groups.length );

				triggerConditionInvalid = ! ! result.error;
				triggerConditionErrorText = result.error || '';

				if ( jsonField ) {
					jsonField.value = result.error || ! hasRows ? '' : JSON.stringify( result.plan );
				}

				showConditionError( scope, result.error );
				markDirty();
			}
		);
	}

	function toggle( card ) {
		var body = bodyOf( card );
		var kindField = fieldEl( card, 'kind' );
		var kind = kindField ? kindField.value : 'action';
		var actionField = fieldEl( card, 'action_key' );
		var actionKey = actionField ? actionField.value : '';

		card.dataset.kind = kind;

		if ( 'email' === kind && openCard === card ) {
			var modeField = fieldEl( card, 'mode' );

			if ( modeField && 'blocks' === modeField.value ) {
				mountEmailFrame( card );
			}
		}

		if ( ! body ) {
			return;
		}

		body.querySelectorAll( ':scope > [data-group]' ).forEach( function ( group ) {
			group.hidden = group.dataset.group !== kind;
		} );
		body.querySelectorAll( ':scope > [data-group] > [data-action-config]' ).forEach( function ( group ) {
			group.hidden = group.dataset.actionConfig !== actionGroup[ actionKey ];
		} );

		var goalEvent = fieldEl( card, 'goal_event' );

		if ( goalEvent ) {
			var goalKind = goalEvent.value === 'status_changed' ? 'status' : 'term';
			body.querySelectorAll( ':scope > [data-group="goal"] > [data-goal-config]' ).forEach( function ( group ) {
				group.hidden = group.dataset.goalConfig !== goalKind;
			} );
		}

		var goalMode = fieldEl( card, 'goal_mode' );
		var goalTimeout = fieldEl( card, 'goal_timeout' );
		var goalTimeoutValue = fieldEl( card, 'goal_timeout_value' );
		var goalTimeoutUnit = fieldEl( card, 'goal_timeout_unit' );
		var optional = goalMode && goalMode.value === 'optional';

		if ( goalTimeout ) {
			goalTimeout.disabled = optional;
		}

		if ( goalTimeoutValue ) {
			goalTimeoutValue.disabled = optional;
		}

		if ( goalTimeoutUnit ) {
			goalTimeoutUnit.disabled = optional;
		}

		if ( kind === 'condition' ) {
			ensureConditionBuilder( card );
		}
	}

	function branchList( card, branch ) {
		var block = ownNode( card, '[data-branch-block="' + branch + '"]' );

		if ( ! block ) {
			return null;
		}

		return block.querySelector( ':scope > .nowcrm-step-list' );
	}

	function bind( card ) {
		var body = bodyOf( card );
		var kindField = fieldEl( card, 'kind' );
		var actionField = fieldEl( card, 'action_key' );

		if ( kindField ) {
			kindField.addEventListener( 'change', function () {
				toggle( card );
				refreshSummary( card );
				refreshAllLists();
			} );
		}

		if ( actionField ) {
			actionField.addEventListener( 'change', function () {
				toggle( card );
				refreshSummary( card );
			} );
		}

		var goalEvent = fieldEl( card, 'goal_event' );

		if ( goalEvent ) {
			goalEvent.addEventListener( 'change', function () {
				toggle( card );
				refreshSummary( card );
			} );
		}

		var goalMode = fieldEl( card, 'goal_mode' );

		if ( goalMode ) {
			goalMode.addEventListener( 'change', function () {
				toggle( card );
				refreshSummary( card );
			} );
		}

		bindDuration( card, 'delay_value', 'delay_unit', 'delay_seconds' );
		bindDuration( card, 'goal_timeout_value', 'goal_timeout_unit', 'goal_timeout' );

		if ( body ) {
			body.addEventListener( 'input', function () {
				markDirty();
				refreshSummary( card );
			} );

			body.addEventListener( 'change', function ( event ) {
				markDirty();
				refreshSummary( card );

				var modeField = event.target.closest ? event.target.closest( '[data-workflow-field="mode"]' ) : null;

				if ( modeField && openCard === card ) {
					if ( 'blocks' === modeField.value ) {
						mountEmailFrame( card );
					} else {
						syncEmailFrame( card );
					}
				}
			} );
		}

		var summaryButton = card.querySelector( ':scope > .nowcrm-step-card__head [data-action="edit"]' );

		if ( summaryButton ) {
			summaryButton.addEventListener( 'click', function () {
				if ( openCard === card ) {
					closeDrawer( true, true );
				} else {
					openDrawer( card );
				}
			} );
		}

		card.querySelectorAll( ':scope > .nowcrm-step-card__head [data-action]' ).forEach( function ( button ) {
			var mode = button.dataset.action;

			if ( mode === 'edit' ) {
				return;
			}

			button.addEventListener( 'click', function () {
				if ( mode === 'insert-after' ) {
					openPicker( { list: card.parentElement, after: card } );
					return;
				}

				if ( mode === 'remove' ) {
					ensureDrawerClearOfRemoved( card );
					card.remove();
					refreshAllLists();
					markDirty();
					return;
				}

				var sibling = mode === 'up' ? card.previousElementSibling : card.nextElementSibling;

				if ( sibling && sibling.classList && sibling.classList.contains( 'nowcrm-step-card' ) ) {
					card.parentElement.insertBefore( card, mode === 'up' ? sibling : sibling.nextSibling );
					refreshAllLists();
					markDirty();
				}
			} );
		} );

		ownNodes( card, '[data-action="add-branch"]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var block = button.closest( '[data-branch-block]' );
				var list = block ? block.querySelector( ':scope > .nowcrm-step-list' ) : null;

				openPicker( { list: list || card.parentElement, after: null } );
			} );
		} );

		toggle( card );
		refreshSummary( card );
	}

	function setStepError( card, message ) {
		var field = ownNode( card, '[data-role="step-error"]' );

		if ( field ) {
			field.textContent = message || '';
			field.hidden = ! message;
		}

		card.classList.toggle( 'nowcrm-step-card--invalid', !! message );
	}

	function addCollectError( card, message, focus ) {
		invalid = true;
		collectErrors.push( { card: card, message: message, focus: focus || null } );
		setStepError( card, message );
	}

	function readIntegerField( card, name, min, max, allowEmpty ) {
		var field = fieldEl( card, name );
		var raw = field ? String( field.value ).trim() : '';

		if ( '' === raw ) {
			return allowEmpty ? { ok: true, value: 0, field: field } : { ok: false, message: integerText, field: field };
		}

		if ( ! /^\d+$/.test( raw ) ) {
			return { ok: false, message: integerText, field: field };
		}

		var value = Number( raw );

		if ( value < min || value > max ) {
			return { ok: false, message: integerRangeText, field: field };
		}

		return { ok: true, value: value, field: field };
	}

	function collect( list ) {
		return Array.prototype.slice.call( list.children ).filter( function ( card ) {
			return card.classList && card.classList.contains( 'nowcrm-step-card' );
		} ).map( function ( card ) {
			var kindField = fieldEl( card, 'kind' );
			var kind = kindField ? kindField.value : 'action';
			var step = { kind: kind };
			setStepError( card, '' );

			if ( kind === 'action' ) {
				var actionField = fieldEl( card, 'action_key' );
				var actionKey = actionField ? actionField.value : '';
				var config = {};

				if ( actionGroup[ actionKey ] === 'term' ) {
					config.term_ids = selectedOptions( card, 'term_ids' ).map( function ( option ) {
						return parseInt( option.value, 10 ) || 0;
					} ).filter( Boolean );
				} else if ( actionGroup[ actionKey ] === 'status' ) {
					var statusField = fieldEl( card, 'status' );
					config.status = statusField ? statusField.value : '';
				} else if ( actionGroup[ actionKey ] === 'sequence' ) {
					var sequenceField = fieldEl( card, 'sequence_id' );
					config.sequence_id = sequenceField ? ( parseInt( sequenceField.value, 10 ) || 0 ) : 0;
				} else if ( actionGroup[ actionKey ] === 'update_contact' ) {
					config.fields = parseLines( ( fieldEl( card, 'contact_fields' ) || {} ).value || '' );
				} else if ( actionGroup[ actionKey ] === 'note' ) {
					config.kind = ( fieldEl( card, 'note_kind' ) || {} ).value || 'note';
					config.title = ( fieldEl( card, 'note_title' ) || {} ).value || '';
					config.body = ( fieldEl( card, 'note_body' ) || {} ).value || '';
				} else if ( actionGroup[ actionKey ] === 'cancel_sequence' ) {
					var cancelField = fieldEl( card, 'cancel_sequence_id' );
					config.sequence_id = cancelField ? ( parseInt( cancelField.value, 10 ) || 0 ) : 0;
				} else if ( actionGroup[ actionKey ] === 'webhook' ) {
					config.url = ( fieldEl( card, 'webhook_url' ) || {} ).value || '';
					config.method = ( fieldEl( card, 'webhook_method' ) || {} ).value || 'POST';
					config.format = ( fieldEl( card, 'webhook_format' ) || {} ).value || 'json';
					config.headers = parseLines( ( fieldEl( card, 'webhook_headers' ) || {} ).value || '' );
					config.payload = parseLines( ( fieldEl( card, 'webhook_payload' ) || {} ).value || '' );
				} else if ( actionGroup[ actionKey ] === 'coupon' ) {
					var couponAmount = fieldEl( card, 'coupon_amount' );
					var couponExpiry = fieldEl( card, 'coupon_expiry_days' );
					var couponUsage = fieldEl( card, 'coupon_usage_limit' );
					var couponRestrict = fieldEl( card, 'coupon_restrict_email' );
					config.prefix = ( fieldEl( card, 'coupon_prefix' ) || {} ).value || 'NOW';
					config.discount_type = ( fieldEl( card, 'coupon_type' ) || {} ).value || 'percent';
					config.amount = couponAmount ? ( parseFloat( couponAmount.value ) || 0 ) : 0;
					config.expiry_days = couponExpiry ? ( parseInt( couponExpiry.value, 10 ) || 0 ) : 0;
					config.usage_limit = couponUsage ? ( parseInt( couponUsage.value, 10 ) || 0 ) : 0;
					config.restrict_email = !!( couponRestrict && couponRestrict.checked );
					config.product_ids = selectedOptions( card, 'coupon_products' ).map( function ( option ) {
						return parseInt( option.value, 10 ) || 0;
					} ).filter( Boolean );
					config.category_ids = selectedOptions( card, 'coupon_categories' ).map( function ( option ) {
						return parseInt( option.value, 10 ) || 0;
					} ).filter( Boolean );
				} else if ( actionGroup[ actionKey ] === 'order_note' ) {
					config.note = ( fieldEl( card, 'order_note' ) || {} ).value || '';
				} else if ( actionGroup[ actionKey ] === 'company' ) {
					var companyField = fieldEl( card, 'company_id' );
					config.company_id = companyField ? ( parseInt( companyField.value, 10 ) || 0 ) : 0;
				}

				step.action_key = actionKey;
				step.config = config;
			} else if ( kind === 'wait' ) {
				var delayValue = readIntegerField( card, 'delay_value', 0, 31536000, true );
				var delayUnit = fieldEl( card, 'delay_unit' );
				var delaySeconds = delayValue.ok ? delayValue.value * ( unitSeconds[ delayUnit ? delayUnit.value : 'seconds' ] || 1 ) : 0;

				if ( ! delayValue.ok ) {
					addCollectError( card, delayValue.message, delayValue.field );
				} else if ( delaySeconds > 31536000 ) {
					addCollectError( card, integerRangeText, delayValue.field );
				}

				step.delay_seconds = delaySeconds;
			} else if ( kind === 'email' ) {
				syncEmailFrame( card );

				step.config = {
					subject: ( fieldEl( card, 'subject' ) || {} ).value || '',
					mode: ( fieldEl( card, 'mode' ) || {} ).value || 'html',
					preheader: ( fieldEl( card, 'preheader' ) || {} ).value || '',
					content: ( fieldEl( card, 'content' ) || {} ).value || ''
				};
			} else if ( kind === 'goal' ) {
				var goalEventField = fieldEl( card, 'goal_event' );
				var goalEventKey = goalEventField ? goalEventField.value : '';
				var goalConfig = { event: goalEventKey };
				var goalMissing = false;

				if ( goalEventKey === 'status_changed' ) {
					goalConfig.statuses = selectedOptions( card, 'goal_statuses' ).map( function ( option ) {
						return option.value;
					} ).filter( Boolean );
					goalMissing = ! goalConfig.statuses.length;
				} else {
					goalConfig.term_ids = selectedOptions( card, 'goal_term_ids' ).map( function ( option ) {
						return parseInt( option.value, 10 ) || 0;
					} ).filter( Boolean );
					goalMissing = ! goalConfig.term_ids.length;
				}

				var goalModeField = fieldEl( card, 'goal_mode' );
				goalConfig.mode = goalModeField ? goalModeField.value : 'required';
				goalConfig.timeout_seconds = 0;

				if ( goalMissing ) {
					addCollectError( card, goalTargetText, goalEventKey === 'status_changed' ? fieldEl( card, 'goal_statuses' ) : fieldEl( card, 'goal_term_ids' ) );
				}

				if ( 'required' === goalConfig.mode ) {
					var goalTimeoutValue = readIntegerField( card, 'goal_timeout_value', 0, 31536000, true );
					var goalTimeoutUnit = fieldEl( card, 'goal_timeout_unit' );

					if ( ! goalTimeoutValue.ok ) {
						addCollectError( card, goalTimeoutValue.message, goalTimeoutValue.field );
					} else {
						goalConfig.timeout_seconds = goalTimeoutValue.value * ( unitSeconds[ goalTimeoutUnit ? goalTimeoutUnit.value : 'seconds' ] || 1 );

						if ( goalConfig.timeout_seconds > 31536000 ) {
							addCollectError( card, integerRangeText, goalTimeoutValue.field );
						}
					}
				}
				step.config = goalConfig;
				var timeoutList = branchList( card, 'timeout' );
				step.timeout = timeoutList ? collect( timeoutList ) : [];
			} else if ( kind === 'split' ) {
				var weightA = readIntegerField( card, 'weight_a', 0, 100, false );
				var weightB = readIntegerField( card, 'weight_b', 0, 100, false );

				if ( ! weightA.ok ) {
					addCollectError( card, weightA.message, weightA.field );
				}

				if ( ! weightB.ok ) {
					addCollectError( card, weightB.message, weightB.field );
				}

				if ( weightA.ok && weightB.ok && weightA.value + weightB.value !== 100 ) {
					addCollectError( card, splitTotalText, weightB.field );
				}

				step.config = { weight_a: weightA.ok ? weightA.value : 0, weight_b: weightB.ok ? weightB.value : 0 };

				var branchA = branchList( card, 'a' );
				var branchB = branchList( card, 'b' );
				step.a = branchA ? collect( branchA ) : [];
				step.b = branchB ? collect( branchB ) : [];
			} else if ( kind === 'condition' ) {
				ensureConditionBuilder( card );
				var conditionPlanValue = null;
				var conditionError = '';
				var conditionFocus = null;
				var jsonField = fieldEl( card, 'conditions_json' );

				if ( card.dataset.conditionMode === 'json' ) {
					var rawCondition = jsonField ? jsonField.value.trim() : '';

					if ( rawCondition === '' ) {
						conditionError = text.empty;
					} else {
						try {
							var parsedCondition = JSON.parse( rawCondition );

							if ( ! parsedCondition || typeof parsedCondition !== 'object' || ! Array.isArray( parsedCondition.groups ) ) {
								conditionError = text.badJson;
							} else {
								conditionPlanValue = parsedCondition;
							}
						} catch ( error ) {
							conditionError = text.badJson;
						}
					}

					conditionFocus = jsonField;
				} else {
					var conditionResult = conditionPlan( card );
					conditionPlanValue = conditionResult.plan;
					conditionError = conditionResult.error;
					conditionFocus = ownNode( card, '.nowcrm-condition-row--invalid [data-cond="field"]' );
				}

				if ( conditionError ) {
					showConditionError( card, conditionError );
					addCollectError( card, conditionError, conditionFocus );
				} else {
					card.classList.remove( 'nowcrm-step-card--invalid' );
					showConditionError( card, '' );
				}

				step.config = { conditions: conditionPlanValue };
				var yes = branchList( card, 'yes' );
				var no = branchList( card, 'no' );
				step.yes = yes ? collect( yes ) : [];
				step.no = no ? collect( no ) : [];
			} else {
				step.config = {};
			}

			return step;
		} );
	}

	root.querySelectorAll( '.nowcrm-step-card' ).forEach( bind );

	if ( addButton ) {
		addButton.addEventListener( 'click', function () {
			openPicker( { list: root, after: null } );
		} );
	}

	if ( picker ) {
		picker.addEventListener( 'click', function ( event ) {
			if ( event.target === picker ) {
				closePicker();
			}
		} );

		picker.querySelectorAll( '[data-picker-close]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				closePicker();
			} );
		} );

		picker.querySelectorAll( '[data-picker-kind]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var kind = button.getAttribute( 'data-picker-kind' );
				var target = pickerTarget;
				closePicker();
				add( target || { list: root, after: null }, kind );
			} );
		} );

		if ( pickerSearch ) {
			pickerSearch.addEventListener( 'input', function () {
				filterPicker( pickerSearch.value );
			} );
		}
	}

	if ( drawer ) {
		drawer.addEventListener( 'cancel', function ( event ) {
			event.preventDefault();
			closeDrawer( true, true );
		} );

		drawer.addEventListener( 'click', function ( event ) {
			if ( event.target === drawer ) {
				closeDrawer( true, true );
			}
		} );

		drawer.querySelectorAll( '[data-drawer-close]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				closeDrawer( true, true );
			} );
		} );

		if ( drawerBack ) {
			drawerBack.addEventListener( 'click', function () {
				drawerBackStep();
			} );
		}

		var doneButton = drawer.querySelector( '[data-drawer-done]' );

		if ( doneButton ) {
			doneButton.addEventListener( 'click', function () {
				closeDrawer( true, true );
			} );
		}

		if ( drawerDelete ) {
			drawerDelete.addEventListener( 'click', function () {
				if ( ! openCard || ! window.confirm( deleteConfirm ) ) {
					return;
				}

				var card = openCard;
				closeDrawer( false, false );
				card.remove();
				refreshAllLists();
				markDirty();
			} );
		}
	}

	document.addEventListener( 'keydown', function ( event ) {
		if ( event.key === 'Escape' && openCard && typeof drawer.showModal !== 'function' && ! ( picker && picker.open ) ) {
			closeDrawer( true, true );
			return;
		}

		if ( ! ( event.metaKey || event.ctrlKey ) || String( event.key ).toLowerCase() !== 's' ) {
			return;
		}

		event.preventDefault();

		if ( saving ) {
			return;
		}

		submitVia( saveButton );
	} );

	function submitVia( button ) {
		if ( typeof form.requestSubmit === 'function' ) {
			if ( button && button.form === form ) {
				form.requestSubmit( button );
			} else {
				form.requestSubmit();
			}
		} else if ( button ) {
			button.click();
		}
	}

	form.addEventListener( 'keydown', function ( event ) {
		if ( event.key !== 'Enter' || event.target.tagName !== 'INPUT' || [ 'submit', 'checkbox', 'radio', 'button' ].indexOf( event.target.type ) >= 0 ) {
			return;
		}

		event.preventDefault();

		if ( ! saving ) {
			submitVia( saveButton );
		}
	} );

	form.addEventListener( 'input', markDirty );
	form.addEventListener( 'change', markDirty );

	document.querySelectorAll( '.nowcrm-automation form' ).forEach( function ( node ) {
		if ( node === form ) {
			return;
		}

		if ( node.hasAttribute( 'data-confirm' ) ) {
			node.onsubmit = null;
		}

		node.addEventListener( 'submit', function ( event ) {
			var message = node.getAttribute( 'data-confirm' );

			if ( message && ! window.confirm( message ) ) {
				event.preventDefault();
				return;
			}

			if ( ! message && dirty && ! window.confirm( text.dirtyLost ) ) {
				event.preventDefault();
				return;
			}

			markClean();
		} );
	} );

	var triggerField = triggerSelect();
	var editTrigger = document.querySelector( '.nowcrm-automation [data-role="edit-trigger"]' );
	var nameField = document.querySelector( '[data-testid="automation-name"]' );
	var nameError = document.querySelector( '[data-role="name-error"]' );

	if ( triggerField ) {
		triggerField.addEventListener( 'change', refreshTriggerSummary );
	}

	[ 'run_once', 'force_run' ].forEach( function ( name ) {
		var control = form.querySelector( '[name="' + name + '"]' );

		if ( control ) {
			control.addEventListener( 'change', renderTriggerChips );
		}
	} );

	var sourcesControl = form.querySelector( '[name="trigger_sources"]' );

	if ( sourcesControl ) {
		sourcesControl.addEventListener( 'input', renderTriggerChips );
	}

	if ( editTrigger && triggerField ) {
		editTrigger.addEventListener( 'click', function ( event ) {
			event.preventDefault();

			if ( triggerField.scrollIntoView ) {
				triggerField.scrollIntoView( { block: 'center' } );
			}

			triggerField.focus( { preventScroll: true } );
		} );
	}

	bindTriggerConditionBuilder();
	refreshTriggerSummary();
	refreshAllLists();

	form.addEventListener( 'submit', function ( event ) {
		if ( saving ) {
			event.preventDefault();
			return;
		}

		invalid = false;
		collectErrors = [];
		var nameMissing = !! ( nameField && ! nameField.value.trim() );

		if ( nameError ) {
			nameError.textContent = nameMissing ? missingNameText : '';
			nameError.hidden = ! nameMissing;
		}

		if ( nameField ) {
			if ( nameMissing ) {
				nameField.setAttribute( 'aria-invalid', 'true' );
			} else {
				nameField.removeAttribute( 'aria-invalid' );
			}
		}

		var steps = collect( root );

		if ( nameMissing ) {
			invalid = true;
		}

		if ( triggerConditionInvalid ) {
			invalid = true;
		}

		if ( invalid ) {
			event.preventDefault();
			showSaveError( triggerConditionInvalid ? ( triggerConditionErrorText || invalidAlert ) : invalidAlert );

			if ( nameMissing && nameField ) {
				nameField.focus( { preventScroll: true } );
			} else if ( triggerConditionInvalid ) {
				var firstTriggerCondition = document.querySelector( '[data-role="trigger-condition-builder"] [data-cond="field"]' );

				if ( firstTriggerCondition ) {
					if ( firstTriggerCondition.scrollIntoView ) {
						firstTriggerCondition.scrollIntoView( { block: 'center' } );
					}

					firstTriggerCondition.focus( { preventScroll: true } );
				}
			} else if ( collectErrors.length ) {
				var firstError = collectErrors[ 0 ];
				openDrawer( firstError.card );

				if ( firstError.focus && firstError.focus.offsetParent !== null ) {
					firstError.focus.focus( { preventScroll: true } );
				}
			}

			return;
		}

		if ( errorBox ) {
			errorBox.hidden = true;
		}

		hidden.value = JSON.stringify( steps );

		if ( ! window.fetch || ! window.FormData ) {
			return;
		}

		var jsonFlag = document.getElementById( 'nowcrm-json-save' );

		if ( jsonFlag ) {
			jsonFlag.value = '1';
		}

		var submitter = event.submitter || null;
		var activating = !! ( submitter && submitter.hasAttribute && submitter.hasAttribute( 'data-automation-activate' ) );
		event.preventDefault();
		submitLive( form, activating ? { save_status: 'active' } : {} );
	} );

	window.addEventListener( 'beforeunload', function ( event ) {
		if ( ! dirty ) {
			return;
		}

		event.preventDefault();
		event.returnValue = '';

		return '';
	} );
}() );
