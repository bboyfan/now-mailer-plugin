/**
 * Sequence editor step cards, delay sync, and Gutenberg frame bridge.
 */
( function () {
	var root = document.querySelector( '.nowcrm-sequence-editor' );
	var steps = document.getElementById( 'nowcrm-sequence-steps' );
	var template = document.getElementById( 'nowcrm-sequence-step-template' );
	var add = document.getElementById( 'nowcrm-add-step' );
	var bar = document.querySelector( '[data-sequence-editor-bar]' );
	var barTitle = document.querySelector( '[data-sequence-editor-title]' );
	var back = document.querySelector( '[data-sequence-back]' );
	var form = document.getElementById( 'nowcrm-sequence-form' );
	var config = window.nowcrmSequenceEditorConfig || {};

	if ( ! root || ! steps || ! template || ! add ) {
		return;
	}

	function reindex() {
		steps.querySelectorAll( '[data-nowcrm-step]' ).forEach( function ( card, index ) {
			card.querySelectorAll( '[name]' ).forEach( function ( field ) {
				field.name = field.name.replace( /^steps\[\d+\]/, 'steps[' + index + ']' );
			} );

			var number = card.querySelector( '[data-step-number]' );

			if ( number ) {
				number.textContent = String( index + 1 );
			}

			var badge = card.querySelector( '[data-step-badge]' );

			if ( badge ) {
				badge.textContent = String( index + 1 );
			}
		} );
	}

	function textareaOf( card ) {
		return card.querySelector( '[data-workflow-field="content"]' );
	}

	function isBlocks( card ) {
		var mode = card.querySelector( '[data-workflow-field="mode"]' );
		return !! mode && 'blocks' === mode.value;
	}

	function frameOf( card ) {
		return card.querySelector( '[data-workflow-frame]' );
	}

	function frameBridge( card ) {
		var frame = frameOf( card );

		if ( ! frame ) {
			return null;
		}

		try {
			return frame.contentWindow && frame.contentWindow.nowcrmEditorBridge ? frame.contentWindow.nowcrmEditorBridge : null;
		} catch ( error ) {
			return null;
		}
	}

	function frameStatus( card, message, isError ) {
		var node = card.querySelector( '[data-sequence-frame-status]' );

		if ( node ) {
			node.textContent = message || '';
			node.classList.toggle( 'is-error', !! isError );
		}
	}

	function syncFrame( card ) {
		var bridge = card.nowcrmBridge;
		var area = textareaOf( card );

		if ( ! bridge || ! area || ! bridge.isReady() ) {
			return false;
		}

		var value = bridge.blocks();

		if ( typeof value !== 'string' ) {
			return false;
		}

		// Untouched content keeps its persisted bytes; the frame only
		// writes back when the user actually changed the blocks.
		if ( bridge.isDirty ? bridge.isDirty() : value !== card.nowcrmSeed ) {
			area.value = value;
		}

		return true;
	}

	function demountFrame( card ) {
		var frame = frameOf( card );

		if ( frame ) {
			frame.remove();
		}

		card.nowcrmBridge = null;
	}

	function seedFrame( card ) {
		var bridge = frameBridge( card );
		var area = textareaOf( card );

		if ( ! bridge || ! bridge.isReady() || ! area ) {
			return false;
		}

		if ( typeof bridge.replaceBlocks !== 'function' ) {
			frameStatus( card, config.failed, true );
			return false;
		}

		var result = bridge.replaceBlocks( area.value );

		if ( ! result || ! result.ready ) {
			frameStatus( card, config.failed, true );
			return false;
		}

		card.nowcrmBridge = bridge;
		card.nowcrmSeed = typeof result.blocks === 'string' ? result.blocks : area.value;
		frameStatus( card, '' );

		return true;
	}

	function mountFrame( card ) {
		var host = card.querySelector( '[data-sequence-frame-host]' );

		if ( ! host || host.querySelector( 'iframe' ) ) {
			return;
		}

		frameStatus( card, config.loading, false );

		var frame = document.createElement( 'iframe' );
		frame.className = 'nowcrm-sequence-frame';
		frame.setAttribute( 'data-workflow-frame', '' );
		frame.title = card.querySelector( '[data-workflow-field="subject"]' )
			? card.querySelector( '[data-workflow-field="subject"]' ).value || '內容編輯器'
			: '內容編輯器';
		frame.src = config.blockEditorUrl;
		host.appendChild( frame );

		var deadline = Date.now() + 25000;

		( function waitForBridge() {
			if ( ! frame.isConnected ) {
				return;
			}

			var bridge = frameBridge( card );

			if ( bridge && bridge.isReady() ) {
				seedFrame( card );
				return;
			}

			if ( Date.now() > deadline ) {
				frameStatus( card, config.failed, true );
				return;
			}

			window.setTimeout( waitForBridge, 250 );
		}() );
	}

	function applyMode( card, mount ) {
		var blocks = isBlocks( card );
		var htmlPane = card.querySelector( '[data-content-html]' );
		var blockPane = card.querySelector( '[data-content-blocks]' );
		var area = textareaOf( card );

		if ( htmlPane ) {
			htmlPane.hidden = blocks;
		}

		if ( blockPane ) {
			blockPane.hidden = ! blocks;
		}

		// Required only in the plain textarea mode: a hidden control
		// must never block native validation, blocks are validated
		// explicitly on submit instead.
		if ( area ) {
			area.required = ! blocks;
		}

		card.setAttribute( 'data-mode', blocks ? 'blocks' : 'html' );

		if ( blocks && mount ) {
			mountFrame( card );
		}
	}

	function changeMode( card ) {
		var area = textareaOf( card );
		var previous = card.getAttribute( 'data-mode' ) || 'html';

		if ( area && 'blocks' === previous ) {
			syncFrame( card );
			card.nowcrmBlocks = area.value;
		} else if ( area ) {
			card.nowcrmHtml = area.value;
		}

		var next = isBlocks( card ) ? 'blocks' : 'html';

		if ( area ) {
			if ( 'blocks' === next ) {
				area.value = typeof card.nowcrmBlocks === 'string' ? card.nowcrmBlocks : ( typeof card.nowcrmHtml === 'string' ? card.nowcrmHtml : area.value );
			} else {
				area.value = typeof card.nowcrmHtml === 'string' ? card.nowcrmHtml : ( typeof card.nowcrmBlocks === 'string' ? card.nowcrmBlocks : '' );
			}
		}

		demountFrame( card );
		applyMode( card, false );

		if ( 'blocks' === next && card.classList.contains( 'is-editing' ) ) {
			mountFrame( card );
		}
	}

	function editingCard() {
		return steps.querySelector( '.is-editing' );
	}

	function updateBar( card ) {
		if ( ! barTitle || ! card ) {
			return;
		}

		var number = card.querySelector( '[data-step-number]' );
		var subject = card.querySelector( '[data-workflow-field="subject"]' );
		var label = '步驟 ' + ( number ? number.textContent : '' );

		if ( subject && subject.value.trim() ) {
			label += ' · ' + subject.value.trim();
		}

		barTitle.textContent = label;
	}

	function openEditor( card, focusSubject ) {
		if ( ! card ) {
			return;
		}

		var current = editingCard();

		if ( current && current !== card ) {
			closeEditor( false );
		}

		steps.querySelectorAll( '.is-editing' ).forEach( function ( other ) {
			if ( other !== card ) {
				other.classList.remove( 'is-editing' );
				demountFrame( other );
			}
		} );

		card.classList.add( 'is-editing' );
		root.classList.add( 'nowcrm-sequence-editor--editing' );

		if ( bar ) {
			bar.hidden = false;
		}

		updateBar( card );
		applyMode( card, false );

		if ( isBlocks( card ) ) {
			mountFrame( card );
		}

		if ( focusSubject ) {
			var subject = card.querySelector( '[data-workflow-field="subject"]' );

			if ( subject ) {
				subject.focus();
			}
		}
	}

	function closeEditor( focusRow ) {
		var card = editingCard();

		if ( card ) {
			syncFrame( card );
			demountFrame( card );
			card.classList.remove( 'is-editing' );
		}

		root.classList.remove( 'nowcrm-sequence-editor--editing' );

		if ( bar ) {
			bar.hidden = true;
		}

		if ( focusRow && card ) {
			var button = card.querySelector( '[data-step-action="edit"]' );

			if ( button ) {
				button.focus();
			}
		}
	}

	function swapDelay( first, second ) {
		[ '[data-delay-value]', '[data-delay-unit]', '[data-delay-remainder]', '[data-delay-seconds]' ].forEach( function ( selector ) {
			var a = first.querySelector( selector );
			var b = second.querySelector( selector );

			if ( a && b ) {
				var value = a.value;
				a.value = b.value;
				b.value = value;
			}
		} );
	}

	function delaySeconds( card ) {
		var value = card.querySelector( '[data-delay-value]' );
		var unit = card.querySelector( '[data-delay-unit]' );
		var remainder = card.querySelector( '[data-delay-remainder]' );
		var hidden = card.querySelector( '[data-delay-seconds]' );

		if ( ! value || ! unit || ! hidden ) {
			return hidden ? Math.max( 0, parseInt( hidden.value, 10 ) || 0 ) : 0;
		}

		var multipliers = { minutes: 60, hours: 3600, days: 86400 };
		var amount = Math.max( 0, parseInt( value.value, 10 ) || 0 );
		var seconds = Math.min( 59, Math.max( 0, parseInt( remainder ? remainder.value : '0', 10 ) || 0 ) );
		var total = amount * ( multipliers[ unit.value ] || 60 ) + seconds;

		return Math.max( 0, Math.min( ( parseInt( config.maxDelaySeconds, 10 ) || 31536000 ), total ) );
	}

	function delayText( seconds ) {
		if ( seconds < 1 ) {
			return '立即';
		}

		var days = Math.floor( seconds / 86400 );
		var hours = Math.floor( ( seconds % 86400 ) / 3600 );
		var minutes = Math.floor( ( seconds % 3600 ) / 60 );
		var rest = seconds % 60;
		var parts = [];

		if ( days ) {
			parts.push( days + ' 天' );
		}

		if ( hours ) {
			parts.push( hours + ' 小時' );
		}

		if ( minutes ) {
			parts.push( minutes + ' 分鐘' );
		}

		if ( rest ) {
			parts.push( rest + ' 秒' );
		}

		return parts.join( ' ' );
	}

	function refreshSummary( card ) {
		var node = card.querySelector( '[data-step-summary]' );
		var subject = card.querySelector( '[data-workflow-field="subject"]' );
		var value = subject ? subject.value.trim() : '';

		if ( node ) {
			node.textContent = delayText( delaySeconds( card ) ) + ' · ' + ( value || '未設定主旨' );
		}
	}

	function refreshTimeline() {
		var previous = 0;

		steps.querySelectorAll( '[data-nowcrm-step]' ).forEach( function ( card, index ) {
			var seconds = delaySeconds( card );
			var hidden = card.querySelector( '[data-delay-seconds]' );
			var summary = card.querySelector( '[data-delay-summary]' );

			if ( hidden ) {
				hidden.value = String( seconds );
			}

			if ( summary ) {
				var text = '加入後 ' + delayText( seconds ) + '（' + seconds + ' 秒）';

				if ( index > 0 ) {
					text += ' · 距上一步 ' + delayText( Math.max( 0, seconds - previous ) );
				}

				summary.textContent = text;
			}

			refreshSummary( card );
			previous = seconds;
		} );
	}

	function initWorkflowEmail( card ) {
		if ( ! card ) {
			return;
		}

		card.dispatchEvent( new CustomEvent( 'nowcrm:workflow-email:init', {
			bubbles: true,
			detail: { scope: card }
		} ) );

		if ( window.NowCRMWorkflowEmail && typeof window.NowCRMWorkflowEmail.init === 'function' ) {
			window.NowCRMWorkflowEmail.init( card );
		}
	}

	add.addEventListener( 'click', function () {
		var fragment = template.content.cloneNode( true );
		steps.appendChild( fragment );

		var card = steps.lastElementChild;

		reindex();
		applyMode( card, false );
		refreshTimeline();
		initWorkflowEmail( card );
		openEditor( card, true );
	} );

	steps.addEventListener( 'input', function ( event ) {
		var card = event.target.closest( '[data-nowcrm-step]' );

		if ( ! card ) {
			return;
		}

		if ( event.target.closest( '[data-nowcrm-delay]' ) ) {
			refreshTimeline();
		} else if ( event.target.closest( '[data-workflow-field="subject"], [data-step-name]' ) ) {
			refreshSummary( card );

			if ( card.classList.contains( 'is-editing' ) ) {
				updateBar( card );
			}
		}
	} );

	steps.addEventListener( 'change', function ( event ) {
		if ( event.target.closest( '[data-nowcrm-delay]' ) ) {
			refreshTimeline();
			return;
		}

		var card = event.target.closest( '[data-nowcrm-step]' );

		if ( card && event.target.matches( '[data-workflow-field="mode"]' ) ) {
			changeMode( card );
		}
	} );

	steps.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( 'button[data-step-action]' );

		if ( ! button ) {
			return;
		}

		var action = button.getAttribute( 'data-step-action' );
		var card = button.closest( '[data-nowcrm-step]' ) || editingCard();

		if ( ! card ) {
			return;
		}

		if ( 'edit' === action ) {
			openEditor( card, true );
			return;
		}

		if ( 'remove' === action ) {
			if ( card === editingCard() ) {
				closeEditor( false );
			}
			card.remove();
		} else if ( 'up' === action && card.previousElementSibling ) {
			var previous = card.previousElementSibling;
			swapDelay( previous, card );
			steps.insertBefore( card, previous );
		} else if ( 'down' === action && card.nextElementSibling ) {
			var next = card.nextElementSibling;
			swapDelay( next, card );
			steps.insertBefore( next, card );
		}

		reindex();

		if ( card.classList.contains( 'is-editing' ) ) {
			updateBar( card );
		}

		refreshTimeline();
	} );

	if ( back ) {
		back.addEventListener( 'click', function () {
			closeEditor( true );
		} );
	}

	if ( form ) {
		form.addEventListener( 'invalid', function ( event ) {
			var field = event.target;
			var card = field.closest ? field.closest( '[data-nowcrm-step]' ) : null;

			if ( card ) {
				// A collapsed step may hold the invalid required field:
				// reveal its editor before the browser focuses it.
				openEditor( card, false );
				return;
			}

			var settings = document.getElementById( 'nowcrm-sequence-settings' );

			if ( settings && settings.contains( field ) ) {
				settings.open = true;
				closeEditor( false );
			}
		}, true );

		form.addEventListener( 'submit', function ( event ) {
			var active = editingCard();
			var invalid = null;

			if ( active ) {
				syncFrame( active );
			}

			steps.querySelectorAll( '[data-nowcrm-step]' ).forEach( function ( card ) {
				var error = card.querySelector( '[data-content-error]' );

				if ( error ) {
					error.hidden = true;
				}

				if ( ! isBlocks( card ) ) {
					return;
				}

				var area = textareaOf( card );

				if ( area && ! String( area.value || '' ).trim() ) {
					invalid = invalid || card;
				}
			} );

			if ( ! invalid ) {
				return;
			}

			event.preventDefault();
			openEditor( invalid, false );

			var error = invalid.querySelector( '[data-content-error]' );

			if ( error ) {
				error.textContent = config.empty;
				error.hidden = false;
			}
		} );
	}

	function toggleAudience() {
		var selected = document.querySelector( 'input[name="audience_type"]:checked' );
		var type = selected ? selected.value : 'all';

		document.querySelectorAll( '[data-audience-panel]' ).forEach( function ( panel ) {
			panel.hidden = panel.getAttribute( 'data-audience-panel' ) !== type;
		} );
	}

	document.querySelectorAll( 'input[name="audience_type"]' ).forEach( function ( input ) {
		input.addEventListener( 'change', toggleAudience );
	} );

	root.classList.add( 'nowcrm-sequence-editor--js' );
	steps.querySelectorAll( '[data-nowcrm-step]' ).forEach( function ( card ) {
		applyMode( card, false );
	} );

	toggleAudience();
	reindex();
	refreshTimeline();
}() );
