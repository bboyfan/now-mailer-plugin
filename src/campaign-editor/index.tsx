import apiFetch from '@wordpress/api-fetch';
import { Modal } from '@wordpress/components';
import { createRoot, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { ContentStep, SettingsStep, TextField, type Draft, type EmailPreview, type TemplateOption } from './composer';
import type { FormEvent } from 'react';
import { ScheduleSection, RecurringHistory, recurringFrequencyLabel, recurringStatusLabel, recurringStatusTone, type RecurringActions, type RecurringPayload, type ScheduleAction, type ScheduleValues } from './schedule';
import type { EditorBridge, EditorBridgeState, EmailDesign } from './bridge';
import {
	RecipientStep,
	type AdvancedCatalog,
	type Audience,
	type RecipientCount,
	type RecipientLookup,
	type RecipientPage,
	type Segment,
	type Term,
} from './recipients';

declare global {
	interface Window {
		nowcrmCampaignWorkspace: {
			endpoint: string;
			filterEndpoint: string;
			nonce: string;
			listUrl: string;
			listLabel: string;
			recurring: boolean;
			emailLogUrl: string;
			testLogUrl: string;
			currentEmail: string;
			timezone: string;
			contentFrameUrl: string;
			campaignId: number | string;
			tab: string;
			codeEditor: Record< string, unknown > | null;
			recurringActions: RecurringActions | null;
		};
	}
}

type State = 'scheduled' | 'sending' | 'paused' | 'sent' | 'cancelled';
type Base = { title: string; status_label: string; sending_enabled: boolean; tracking_enabled: boolean };
type Editing = Base & { state: 'draft'; draft: Draft; revision: string; lists: Term[]; tags: Term[]; segments: Segment[]; advanced?: AdvancedCatalog | null; templates?: TemplateOption[] };
type VariantStats = { subject: string; accepted: number; opened: number; clicked: number; unsubscribed: number };
type Report = Base & {
	state: State;
	subject: string;
	schedule: string;
	schedule_end: string;
	links: Array< { url: string; recipients: number } >;
	finished: string;
	variants?: Record< 'a' | 'b', VariantStats >;
	jobs: Record< 'total' | 'queued' | 'sending' | 'accepted' | 'suppressed' | 'failed' | 'unknown' | 'cancelled', number >;
	metrics: Record< 'opened' | 'clicked' | 'bounce' | 'complaint' | 'unsubscribe', number >;
};
type ReportRecipient = {
	id: number;
	contact_id: number;
	email: string;
	name: string;
	recipient: string;
	status: string;
	delivery_status: string;
	attempts: number;
	last_error: string;
	opened: boolean;
	clicked: boolean;
	click_count: number;
	retryable: boolean;
};
type ReportRecipientPage = {
	items: ReportRecipient[];
	total: number;
	page: number;
	per_page: number;
	pages: number;
	filter: string;
	link: string;
	search: string;
	counts: Record< string, number >;
	filters: Record< string, string >;
	tracking_enabled: boolean;
	tracking: { open: boolean; click: boolean; has_open: boolean; has_click: boolean };
	links: Array<{ url: string; recipients: number }>;
	tags: Term[];
};
type ReportAction = 'add_tag' | 'remove_tag' | 'retry';
type Workspace = Editing | Report;
type Review = { count: number; token: string; sender: string; audience: string; ready: boolean; sample: string[]; reply_to: string; preview: EmailPreview };
type Operation = 'unschedule' | 'pause' | 'resume' | 'cancel';
type Dialog = 'test' | 'confirm' | 'cancel' | 'preview' | 'template';

const config = window.nowcrmCampaignWorkspace;
const steps = config.recurring
	? [ __( '郵件內容', 'now-mailer' ), __( '設定', 'now-mailer' ), __( '寄送紀錄', 'now-mailer' ) ]
	: [ __( '內容', 'now-mailer' ), __( '主旨與設定', 'now-mailer' ), __( '收件人', 'now-mailer' ), __( '檢查與寄送', 'now-mailer' ) ];
const initialStep = config.recurring
	? config.tab === 'settings' ? 1 : config.tab === 'history' ? 2 : 0
	: 0;

function messageOf( reason: unknown ): string {
	if ( reason && typeof reason === 'object' && 'message' in reason && typeof reason.message === 'string' ) {
		return reason.message;
	}

	return '';
}

function codeOf( reason: unknown ): string {
	if ( reason && typeof reason === 'object' && 'code' in reason && typeof reason.code === 'string' ) {
		return reason.code;
	}

	return '';
}

function request< T >( suffix = '', method = 'GET', data?: object, query: Record< string, string > = {}, signal?: AbortSignal ) {
	const url = new URL( config.endpoint );
	const route = url.searchParams.get( 'rest_route' );
	if ( route ) {
		url.searchParams.set( 'rest_route', route + suffix );
	} else {
		url.pathname = url.pathname.replace( /\/$/, '' ) + suffix;
	}
	for ( const [ key, value ] of Object.entries( query ) ) {
		url.searchParams.set( key, value );
	}
	return apiFetch< T >( {
		url: url.toString(),
		method,
		data,
		cache: 'no-store',
		signal,
		headers: { 'X-WP-Nonce': config.nonce },
	} );
}

/**
 * Render the raw HTML currently in the editor. The preview endpoint is
 * read-only, so the live pane never saves or advances the draft revision.
 */
function previewHtml( html: string, signal?: AbortSignal ) {
	return request< EmailPreview >( '/preview', 'POST', { html }, {}, signal );
}

/**
 * Draft-only, read-only recipient reads. The audience travels in the request
 * body, so previews never save the draft or touch the review snapshot.
 */
function fetchRecipients( audience: Audience, page: number ) {
	return request< RecipientPage >( '/recipients', 'POST', { audience, page } );
}

function fetchRecipientCount( audience: Audience, signal: AbortSignal ) {
	return request< RecipientCount >( '/recipients', 'POST', { audience, count_only: true }, {}, signal );
}

function fetchRecipientOptions( field: string, search: string, selected: string[] ) {
	const url = new URL( config.filterEndpoint );
	url.searchParams.set( 'field', field );
	url.searchParams.set( 'search', search );
	url.searchParams.set( 'selected', selected.join( ',' ) );

	return apiFetch< { options: RecipientLookup[] } >( {
		url: url.toString(),
		method: 'GET',
		cache: 'no-store',
		headers: { 'X-WP-Nonce': config.nonce },
	} );
}

function fetchReportRecipients( params: { filter: string; link: string; search: string; page: number } ) {
	return request< ReportRecipientPage >( '/report-recipients', 'GET', undefined, {
		filter: params.filter,
		link: params.link,
		search: params.search,
		page: String( params.page ),
	} );
}

function runReportAction( data: Record< string, unknown > ) {
	return request< { action: string; contacts?: number; changed?: number; retried?: number; skipped?: number; reasons?: Record< string, number >; done: boolean; next_after: number; upper: number } >(
		'/report-recipients/actions',
		'POST',
		data
	);
}

function WorkspaceApp() {
	const [ data, setData ] = useState< Workspace | null >( null );
	const [ draft, setDraft ] = useState< Draft | null >( null );
	const [ step, setStep ] = useState( initialStep );
	const [ dirty, setDirty ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ notice, setNotice ] = useState( '' );
	const [ review, setReview ] = useState< Review | null >( null );
	const [ preview, setPreview ] = useState< EmailPreview | null >( null );
	const [ dialog, setDialog ] = useState< Dialog | null >( null );
	const [ mobile, setMobile ] = useState( false );
	const [ email, setEmail ] = useState( config.currentEmail );
	const [ schedule, setSchedule ] = useState( '' );
	const [ scheduleEnd, setScheduleEnd ] = useState( '' );
	const [ timing, setTiming ] = useState< 'now' | 'fixed' | 'range' >( 'now' );
	const timed = timing !== 'now';
	const [ confirmReady, setConfirmReady ] = useState( false );
	const [ templates, setTemplates ] = useState< TemplateOption[] >( [] );
	const [ templateId, setTemplateId ] = useState( 0 );
	const [ recurring, setRecurring ] = useState< RecurringPayload | null >( null );
	const selectedTemplate = templates.find( ( template ) => template.id === templateId ) ?? null;

	const frameRef = useRef< HTMLIFrameElement | null >( null );
	const bridgeRef = useRef< EditorBridge | null >( null );
	const [ frameKey, setFrameKey ] = useState( 0 );
	const [ frameLoads, setFrameLoads ] = useState( 0 );
	const [ frameState, setFrameState ] = useState< EditorBridgeState >( { ready: false, dirty: false, revision: '', design: { body: '', content: '', heading: '', text: '', link: '' } } );
	const [ frameError, setFrameError ] = useState( '' );
	const [ previewError, setPreviewError ] = useState( '' );
	const [ previewLoading, setPreviewLoading ] = useState( false );
	const [ autosaveState, setAutosaveState ] = useState< 'idle' | 'saving' | 'saved' >( 'idle' );
	const autosaveFeedback = autosaveState === 'saving'
		? <span className="description" role="status">{ __( '自動儲存中…', 'now-mailer' ) }</span>
		: autosaveState === 'saved'
			? <span className="description">{ __( '已自動儲存。', 'now-mailer' ) }</span>
			: null;
	const previewSeq = useRef( 0 );
	const editVersion = useRef( 0 );
	const pendingSave = useRef< Promise< Workspace | null > | null >( null );
	const autosaveFailed = useRef( false );

	const accept = ( next: Workspace ) => {
		setData( next );
		if ( next.state === 'draft' ) {
			setDraft( next.draft );
			if ( next.templates ) {
				setTemplates( next.templates );
			}
		}
		setDirty( false );
	};

	const showError = ( reason: unknown ) => {
		setError( messageOf( reason ) || __( '無法完成操作，請再試一次。', 'now-mailer' ) );
	};

	useEffect( () => {
		request< Workspace >().then( accept ).catch( showError );
	}, [] );

	useEffect( () => {
		if ( ! config.recurring ) {
			return;
		}

		request< RecurringPayload >( '/recurring' ).then( setRecurring ).catch( showError );
	}, [] );

	useEffect( () => {
		if ( data?.state !== 'sending' && data?.state !== 'scheduled' ) {
			return;
		}
		let active = true;
		let inFlight = false;
		const timer = window.setInterval( async () => {
			if ( document.hidden || inFlight || busy ) {
				return;
			}
			inFlight = true;
			try {
				const next = await request< Workspace >();
				if ( active ) {
					accept( next );
				}
			} catch ( reason ) {
				if ( active ) {
					showError( reason );
				}
			} finally {
				inFlight = false;
			}
		}, 4000 );
		return () => {
			active = false;
			window.clearInterval( timer );
		};
	}, [ data?.state, busy ] );

	// Connect to the same-origin editor frame once its bundle exposes the bridge.
	useEffect( () => {
		if ( step !== 0 || draft?.mode !== 'blocks' ) {
			return;
		}

		let unsubscribe = () => {};
		let unsubscribeTemplate = () => {};
		let timer = 0;
		let tries = 0;
		const connect = () => {
			const bridge = frameRef.current?.contentWindow?.nowcrmEditorBridge;
			if ( bridge ) {
				if ( Number( bridge.campaignId() ) !== Number( config.campaignId ) ) {
					setFrameError( __( '編輯器與這封電子報不一致。請重新載入。', 'now-mailer' ) );
					return;
				}
				bridgeRef.current = bridge;
				setFrameError( '' );
				unsubscribe = bridge.subscribe( ( state ) => {
					setFrameState( state );
					if ( state.dirty ) {
						autosaveFailed.current = false;
						setAutosaveState( 'idle' );
					}
				} );
				unsubscribeTemplate = bridge.subscribeTemplatePicker( () => {
					setError( '' );
					setTemplateId( 0 );
					setDialog( 'template' );
				} );
				return;
			}
			tries += 1;
			if ( tries > 40 ) {
				setFrameError( __( '無法載入 Gutenberg 編輯器。請重新載入。', 'now-mailer' ) );
				return;
			}
			timer = window.setTimeout( connect, 250 );
		};

		setFrameState( { ready: false, dirty: false, revision: '', design: { body: '', content: '', heading: '', text: '', link: '' } } );
		connect();

		return () => {
			window.clearTimeout( timer );
			unsubscribe();
			unsubscribeTemplate();
			bridgeRef.current = null;
		};
	}, [ frameLoads, frameKey, step, draft?.mode ] );

	useEffect( () => {
		if ( ! dirty ) {
			return;
		}
		const protect = ( event: BeforeUnloadEvent ) => { event.preventDefault(); event.returnValue = ''; };
		window.addEventListener( 'beforeunload', protect );
		return () => window.removeEventListener( 'beforeunload', protect );
	}, [ dirty ] );

	const perform = async ( operation: () => Promise< void > ) => {
		setBusy( true );
		setError( '' );
		setNotice( '' );
		try {
			await operation();
		} catch ( reason ) {
			showError( reason );
		} finally {
			setBusy( false );
		}
	};

	const edit = < K extends keyof Draft >( field: K, value: Draft[ K ] ) => {
		editVersion.current += 1;
		autosaveFailed.current = false;
		setAutosaveState( 'idle' );
		setDraft( ( previous ) => previous ? { ...previous, [ field ]: value } : previous );
		setDirty( true );
		setReview( null );
		setConfirmReady( false );
	};

	/**
	 * Resolve the frame buffer for a guarded write.
	 *
	 * The frame must be ready and mounted at the parent revision. A clean stale
	 * frame must not be silently rebased, because it could later overwrite newer
	 * content. A clean matching frame keeps the saved parent blocks for the PUT,
	 * but its captured serialization is what markSaved compares against, since
	 * serialization can differ from persisted markup.
	 */
	const editableBlocks = ( revision: string ): { blocks: string; captured: string; dirty: boolean; design: EmailDesign } => {
		const bridge = bridgeRef.current;
		if ( ! draft || ! bridge || ! bridge.isReady() ) {
			throw new Error( __( 'Gutenberg 編輯器尚未載入完成，請稍候再試。', 'now-mailer' ) );
		}
		if ( bridge.revision() !== revision ) {
			throw new Error( __( '編輯器內容來自較舊的版本。請重新載入頁面後再試。', 'now-mailer' ) );
		}

		const captured = bridge.blocks();
		if ( captured === null ) {
			throw new Error( __( 'Gutenberg 編輯器尚未載入完成，請稍候再試。', 'now-mailer' ) );
		}

		const frameDirty = bridge.isDirty();
		return { blocks: frameDirty ? captured : draft.blocks, captured, dirty: frameDirty, design: bridge.design() };
	};

	const save = async (): Promise< Workspace | null > => {
		if ( pendingSave.current ) {
			return pendingSave.current;
		}

		const run = async (): Promise< Workspace | null > => {
			if ( data?.state !== 'draft' || ! draft ) {
				return data;
			}

			let submitted: Draft = draft;
			let bridge = bridgeRef.current;
			let frameDirty = false;
			let frameResolved = false;
			let captured = '';
			let capturedDesign: EmailDesign | null = null;

			if ( draft.mode === 'blocks' && frameRef.current !== null ) {
				const resolved = editableBlocks( data.revision );
				submitted = { ...draft, blocks: resolved.blocks, design: resolved.design };
				frameDirty = resolved.dirty;
				frameResolved = true;
				captured = resolved.captured;
				capturedDesign = resolved.design;
			} else {
				bridge = null;
			}

			if ( ! dirty && ! frameDirty ) {
				return data;
			}

			const version = editVersion.current;
			const next = await request< Workspace >( '', 'PUT', { draft: submitted, revision: data.revision } );

			if ( bridge && frameResolved && capturedDesign && next.state === 'draft' && submitted.mode === 'blocks' ) {
				// Compare the frame against what it actually serialized, not the
				// persisted markup, and keep its revision in sync.
				bridge.markSaved( next.revision, captured, capturedDesign );
			}

			const frameStillDirty = !! ( bridge && frameResolved && bridge.isDirty() );
			if ( version === editVersion.current && ! frameStillDirty ) {
				accept( next );
			} else if ( next.state === 'draft' ) {
				// Do not clobber text or block edits made while the write was in
				// flight. The next save (manual or autosave) flushes them.
				setData( next );
				if ( next.templates ) {
					setTemplates( next.templates );
				}
				setDraft( ( previous ) => previous ? {
					...previous,
					...( submitted.mode === 'blocks' ? { blocks: submitted.blocks, design: submitted.design } : {} ),
				} : next.draft );
				setDirty( true );
			} else {
				accept( next );
			}

			return next;
		};

		const promise = run();
		pendingSave.current = promise;
		try {
			return await promise;
		} finally {
			if ( pendingSave.current === promise ) {
				pendingSave.current = null;
			}
		}
	};

	useEffect( () => {
		if ( busy || data?.state !== 'draft' || ! draft || ( ! dirty && ! frameState.dirty ) ) {
			return;
		}

		const autosaveNow = () => {
			if ( pendingSave.current || busy ) {
				return;
			}
			setAutosaveState( 'saving' );
			void perform( async () => {
				try {
					await save();
					autosaveFailed.current = false;
					setAutosaveState( 'saved' );
				} catch ( reason ) {
					autosaveFailed.current = true;
					setAutosaveState( 'idle' );
					throw reason;
				}
			} );
		};

		// FluentCRM waits five seconds after a change, then forces one write
		// per minute while edits remain. A failed write backs off to a minute
		// instead of hammering a broken connection.
		const timer = window.setTimeout( autosaveNow, autosaveFailed.current ? 60000 : 5000 );
		const interval = window.setInterval( autosaveNow, 60000 );
		return () => {
			window.clearTimeout( timer );
			window.clearInterval( interval );
		};
	}, [ dirty, frameState.dirty, busy, data?.state, data?.state === 'draft' ? data.revision : '', draft ] );

	const saveSchedule = ( values: ScheduleValues ) => void perform( async () => {
		setRecurring( await request< RecurringPayload >( '/recurring', 'PUT', values ) );
		setNotice( __( '已儲存排程。', 'now-mailer' ) );
	} );

	const recurringAction = ( op: ScheduleAction ) => void perform( async () => {
		// Activation and child generation use the stored content, so flush
		// pending edits first instead of acting on the previous revision.
		if ( op === 'resume' || op === 'generate' ) {
			await save();
		}

		setRecurring( await request< RecurringPayload >( '/recurring', 'POST', { op } ) );
		setNotice(
			op === 'generate'
				? __( '已產生這一期的子電子報。', 'now-mailer' )
				: op === 'pause'
				? __( '已暫停定期寄送。', 'now-mailer' )
				: op === 'resume'
				? __( '已恢復定期寄送。', 'now-mailer' )
				: __( '已停用定期寄送。', 'now-mailer' )
		);
	} );

	const duplicateRecurring = ( event: FormEvent< HTMLFormElement > ) => {
		event.preventDefault();
		const form = event.currentTarget;
		void perform( async () => {
			await save();
			form.submit();
		} );
	};

	const deleteRecurring = ( event: FormEvent< HTMLFormElement > ) => {
		event.preventDefault();
		const form = event.currentTarget;

		if ( ! window.confirm( __( '刪除定期電子報會一併刪除子電子報。有子電子報在排程、寄送或暫停中時不會刪除。確定繼續？', 'now-mailer' ) ) ) {
			return;
		}

		form.submit();
	};

	const loadReview = ( current: Editing ) => request< Review >( '/review', 'GET', undefined, { revision: current.revision } );

	const goTo = ( next: number ) => void perform( async () => {
		const current = await save();
		if ( ! config.recurring && next === 3 && current?.state === 'draft' ) {
			setReview( await loadReview( current ) );
		}
		setStep( next );
		window.requestAnimationFrame( () => document.querySelector< HTMLElement >( '.nowcrm-workspace__panel h2' )?.focus() );
	} );

	const switchMode = ( mode: Draft[ 'mode' ] ) => void perform( async () => {
		if ( data?.state !== 'draft' || ! draft || draft.mode === mode ) {
			return;
		}

		if ( draft.mode === 'blocks' ) {
			const { blocks, design } = editableBlocks( data.revision );
			// Persist the current blocks, design, and the new mode in one guarded write.
			accept( await request< Workspace >( '', 'PUT', { draft: { ...draft, blocks, design, mode }, revision: data.revision } ) );
			return;
		}

		accept( await request< Workspace >( '', 'PUT', { draft: { ...draft, mode }, revision: data.revision } ) );
	} );

	const closePreview = () => {
		previewSeq.current += 1;
		setPreviewLoading( false );
		setDialog( null );
	};

	const openPreview = () => {
		setError( '' );
		setPreview( null );
		setPreviewError( '' );
		setPreviewLoading( true );
		setMobile( false );
		setDialog( 'preview' );
		const sequence = ++previewSeq.current;

		let pending: Promise< EmailPreview >;
		if ( data?.state !== 'draft' || ! draft ) {
			// Reports and confirmed campaigns preview the frozen snapshot.
			pending = request< EmailPreview >( '/preview' );
		} else if ( draft.mode === 'html' ) {
			pending = request< EmailPreview >( '/preview', 'POST', { html: draft.html } );
		} else if ( frameRef.current !== null ) {
			const bridge = bridgeRef.current;
			if ( ! bridge || ! bridge.isReady() ) {
				setPreviewLoading( false );
				setPreviewError( __( 'Gutenberg 編輯器尚未載入完成，請稍候再試。', 'now-mailer' ) );
				return;
			}
			if ( bridge.revision() !== data.revision ) {
				setPreviewLoading( false );
				setPreviewError( __( '編輯器內容來自較舊的版本。請重新載入頁面後再試。', 'now-mailer' ) );
				return;
			}
			const blocks = bridge.blocks();
			if ( blocks === null ) {
				setPreviewLoading( false );
				setPreviewError( __( 'Gutenberg 編輯器尚未載入完成，請稍候再試。', 'now-mailer' ) );
				return;
			}
			pending = request< EmailPreview >( '/preview', 'POST', { blocks, design: bridge.design() } );
		} else {
			// The content frame unmounts on other steps; preview the saved draft.
			pending = request< EmailPreview >( '/preview', 'POST', { blocks: draft.blocks, design: draft.design } );
		}

		pending
			.then( ( result ) => {
				if ( previewSeq.current === sequence ) {
					setPreview( result );
					setPreviewLoading( false );
				}
			} )
			.catch( ( reason: unknown ) => {
				if ( previewSeq.current !== sequence ) {
					return;
				}
				setPreviewError( messageOf( reason ) || __( '無法產生預覽，請稍後再試。', 'now-mailer' ) );
				setPreviewLoading( false );
			} );
	};

	const delivery = ( op: Operation ) => void perform( async () => {
		accept( await request< Workspace >( '/delivery', 'POST', { op } ) );
		setDialog( null );
		setStep( 0 );
		setReview( null );
	} );

	const applyTemplate = () => void perform( async () => {
		if ( data?.state !== 'draft' || ! selectedTemplate ) {
			return;
		}
		const current = await save();
		if ( ! current || current.state !== 'draft' ) {
			return;
		}
		accept( await request< Workspace >( '', 'POST', { template_id: selectedTemplate.id, revision: current.revision } ) );
		// The applied template replaces the source body, so the frame must read
		// the stored campaign again.
		setFrameKey( ( value ) => value + 1 );
		setTemplateId( 0 );
		setDialog( null );
		setNotice( __( '已套用範本並儲存草稿。', 'now-mailer' ) );
	} );

	const submit = () => void perform( async () => {
		if ( ! review ) {
			return;
		}
		try {
			accept( await request< Workspace >( '/delivery', 'POST', {
				op: 'confirm', token: review.token, schedule: timed ? schedule : '', schedule_end: timing === 'range' ? scheduleEnd : '',
			} ) );
			setDialog( null );
		} catch ( reason ) {
			if ( codeOf( reason ) === 'nowcrm_review_changed' ) {
				setDialog( null );
				const next = await request< Workspace >();
				accept( next );
				setReview( next.state === 'draft' ? await loadReview( next ) : null );
			}
			throw reason;
		}
	} );

	const feedback = (
		<>
			{ error && <p className="nowcrm-workspace__message" role="alert">{ error }</p> }
			{ notice && <p className="nowcrm-workspace__message" role="status">{ notice }</p> }
		</>
	);
	if ( ! data ) {
		return error ? feedback : <p role="status">{ __( '正在載入電子報…', 'now-mailer' ) }</p>;
	}

	const frame = draft?.mode === 'blocks' && step === 0 ? (
		<iframe
			key={ frameKey }
			ref={ frameRef }
			className="nowcrm-workspace__frame-editor"
			title={ __( 'Gutenberg 內容編輯器', 'now-mailer' ) }
			src={ config.contentFrameUrl }
			onLoad={ () => setFrameLoads( ( value ) => value + 1 ) }
		/>
	) : null;

	return (
		<div className="nowcrm-workspace">
			<header className="nowcrm-workspace__header">
				<div className="nowcrm-workspace__heading">
					<a href={ config.listUrl }>{ config.listLabel || __( '← 電子報', 'now-mailer' ) }</a>
					<div className="nowcrm-workspace__title">
						<h1>{ data.title }</h1>
						{ config.recurring && recurring ? (
							<span className={ 'nowcrm-status-pill ' + recurringStatusTone( recurring.recurring.status ) }>{ recurringStatusLabel( recurring.recurring.status ) }</span>
						) : (
							<span className="nowcrm-status-pill">{ data.status_label }</span>
						) }
					</div>
					{ config.recurring && recurring && (
						<p className="nowcrm-workspace__meta">
							{ recurringFrequencyLabel( recurring.recurring ) } · { sprintf( __( '已產生 %d 封', 'now-mailer' ), recurring.child_count ) }
						</p>
					) }
				</div>
				<div className="nowcrm-workspace__actions">
					{ ! ( data.state === 'draft' && step === 0 ) && <button type="button" className="button" disabled={ busy } onClick={ openPreview }>{ __( '預覽郵件', 'now-mailer' ) }</button> }
					{ data.state === 'draft' && <button type="button" className="button" disabled={ busy || ! data.sending_enabled } onClick={ () => { setError( '' ); setDialog( 'test' ); } }>{ __( '寄測試信', 'now-mailer' ) }</button> }
					{ ! config.recurring && <button type="button" className="button" disabled={ busy } onClick={ () => void perform( async () => {
						await save();
						const copy = await request< { url: string } >( '/duplicate', 'POST' );
						window.location.assign( copy.url );
					} ) }>{ __( '複製電子報', 'now-mailer' ) }</button> }
				</div>
			</header>
			{ ! dialog && ! ( config.recurring && step === 1 ) && feedback }
			{ ! config.recurring && ! data.sending_enabled && <p className="nowcrm-workspace__message" role="status">{ __( 'NOW Mailer 寄送已關閉。請到設定開啟後再寄送。', 'now-mailer' ) }</p> }
			{ data.state === 'draft' && draft ? (
				<>
					<nav className="nowcrm-workspace__steps" aria-label={ config.recurring ? __( '定期寄送分頁', 'now-mailer' ) : __( '電子報步驟', 'now-mailer' ) }>
						{ steps.map( ( title, index ) => (
							<button type="button" key={ title } disabled={ busy } aria-current={ index === step ? 'step' : undefined } onClick={ () => goTo( index ) }>{ title }</button>
						) ) }
					</nav>
					<div className="nowcrm-workspace__form" aria-busy={ busy } inert={ busy }>
						{ config.recurring && recurring && (
							<div hidden={ step !== 1 }>
								<ScheduleSection
									data={ recurring }
									busy={ busy }
									error={ error }
									notice={ notice }
									actions={ config.recurringActions }
									onSave={ saveSchedule }
									onAction={ recurringAction }
									onDuplicate={ duplicateRecurring }
									onDelete={ deleteRecurring }
								/>
							</div>
						) }
						{ step === 0 && (
							<>
								{ config.recurring && (
									<section className="nowcrm-workspace__panel" aria-labelledby="nowcrm-message">
										<h2 id="nowcrm-message" tabIndex={ -1 }>{ __( '郵件主旨與預覽文字', 'now-mailer' ) }</h2>
										<TextField
											label={ draft.ab.enabled ? __( '郵件主旨（A 版）', 'now-mailer' ) : __( '郵件主旨', 'now-mailer' ) }
											value={ draft.subject }
											onChange={ ( value ) => edit( 'subject', value ) }
										/>
										<TextField label={ __( '預覽文字', 'now-mailer' ) } value={ draft.preheader } onChange={ ( value ) => edit( 'preheader', value ) } />
									</section>
								) }
								<ContentStep
									draft={ draft }
									change={ edit }
									onModeChange={ switchMode }
									busy={ busy }
									frame={ frame }
									frameReady={ frameState.ready }
									frameError={ frameError }
									onReloadFrame={ () => { setFrameError( '' ); setFrameKey( ( value ) => value + 1 ); } }
									onPreview={ openPreview }
									previewHtml={ previewHtml }
								/>
							</>
						) }
						{ step === 1 && ( config.recurring ? (
							<>
								{ ! recurring && <section className="nowcrm-workspace__panel"><p role="status">{ __( '正在載入排程…', 'now-mailer' ) }</p></section> }
								<RecipientStep
									audience={ draft.audience }
									lists={ data.lists }
									tags={ data.tags }
									segments={ data.segments }
									catalog={ data.advanced ?? null }
									busy={ busy }
									onChange={ ( value ) => edit( 'audience', value ) }
									fetchRecipients={ fetchRecipients }
									fetchRecipientCount={ fetchRecipientCount }
									fetchOptions={ fetchRecipientOptions }
								/>
								<SettingsStep draft={ draft } change={ edit } showMessage={ false } />
							</>
						) : <SettingsStep draft={ draft } change={ edit } /> ) }
						{ step === 2 && ( config.recurring ? (
							recurring ? <RecurringHistory data={ recurring } /> : <section className="nowcrm-workspace__panel"><p role="status">{ __( '正在載入寄送紀錄…', 'now-mailer' ) }</p></section>
						) : (
							<RecipientStep
								audience={ draft.audience }
								lists={ data.lists }
								tags={ data.tags }
								segments={ data.segments }
								catalog={ data.advanced ?? null }
								busy={ busy }
								onChange={ ( value ) => edit( 'audience', value ) }
								fetchRecipients={ fetchRecipients }
								fetchRecipientCount={ fetchRecipientCount }
								fetchOptions={ fetchRecipientOptions }
							/>
						) ) }
						{ step === 3 && (
							<section className="nowcrm-workspace__panel" aria-labelledby="nowcrm-review">
								<h2 id="nowcrm-review" tabIndex={ -1 }>{ __( '檢查與寄送', 'now-mailer' ) }</h2>
								<dl className="nowcrm-workspace__summary">
									<dt>{ __( '郵件主旨', 'now-mailer' ) }</dt><dd>{ draft.subject || '—' }</dd>
									{ draft.ab.enabled && <><dt>{ __( '郵件主旨（B 版）', 'now-mailer' ) }</dt><dd>{ draft.ab.subject_b || '—' }</dd></> }
									<dt>{ __( '預覽文字', 'now-mailer' ) }</dt><dd>{ draft.preheader || '—' }</dd>
									<dt>{ __( '寄件者', 'now-mailer' ) }</dt><dd>{ review?.sender || '—' }</dd>
									<dt>{ __( '回覆地址', 'now-mailer' ) }</dt><dd>{ review?.reply_to || '—' }</dd>
									<dt>{ __( '收件對象', 'now-mailer' ) }</dt><dd>{ review?.audience || '—' }</dd>
									<dt>{ __( '符合人數', 'now-mailer' ) }</dt><dd>{ review?.count.toLocaleString() ?? '—' }</dd>
								</dl>
								{ review && (
									<div className="nowcrm-workspace__review-preview">
										<h3>{ __( '郵件正文預覽', 'now-mailer' ) }</h3>
										<iframe title={ __( '檢查寄送正文', 'now-mailer' ) } sandbox="" srcDoc={ review.preview.html } />
										{ review.sample.length > 0 && (
											<details><summary>{ __( '查看部分符合的收件人', 'now-mailer' ) }</summary><ul>{ review.sample.map( ( recipient ) => <li key={ recipient }>{ recipient }</li> ) }</ul></details>
										) }
									</div>
								) }
								<details>
									<summary>{ __( '開信與點擊追蹤', 'now-mailer' ) }</summary>
									<div className="nowcrm-workspace__fields">
										{ ! data.tracking_enabled && <p>{ __( '網站設定已停用開信與點擊追蹤。', 'now-mailer' ) }</p> }
										<label><input type="checkbox" disabled={ ! data.tracking_enabled } checked={ draft.tracking.open } onChange={ ( e ) => edit( 'tracking', { ...draft.tracking, open: e.target.checked } ) } /> { __( '記錄開信', 'now-mailer' ) }</label>
										<label><input type="checkbox" disabled={ ! data.tracking_enabled } checked={ draft.tracking.click } onChange={ ( e ) => edit( 'tracking', { ...draft.tracking, click: e.target.checked } ) } /> { __( '記錄點擊', 'now-mailer' ) }</label>
									</div>
								</details>
								<fieldset className="nowcrm-workspace__choices">
									<legend>{ __( '寄送時間', 'now-mailer' ) }</legend>
									<label><input type="radio" name="timing" checked={ timing === 'now' } onChange={ () => setTiming( 'now' ) } /> { __( '立即寄送', 'now-mailer' ) }</label>
									<label><input type="radio" name="timing" checked={ timing === 'fixed' } onChange={ () => setTiming( 'fixed' ) } /> { __( '指定日期與時間', 'now-mailer' ) }</label>
									<label><input type="radio" name="timing" checked={ timing === 'range' } onChange={ () => setTiming( 'range' ) } /> { __( '在指定時段內分散寄送', 'now-mailer' ) }</label>
									{ timed && <TextField label={ __( '開始時間', 'now-mailer' ) + ' · ' + config.timezone } type="datetime-local" value={ schedule } onChange={ setSchedule } /> }
									{ timing === 'range' && <TextField label={ __( '結束時間', 'now-mailer' ) + ' · ' + config.timezone } type="datetime-local" value={ scheduleEnd } onChange={ setScheduleEnd } /> }
								</fieldset>
								{ review && ! review.ready && <p className="description">{ __( '寄送前須填寫主旨和正文，並至少選出一位符合條件的收件人。', 'now-mailer' ) }</p> }
								{ ! review && <button type="button" className="button" onClick={ () => goTo( 3 ) }>{ __( '更新檢查結果', 'now-mailer' ) }</button> }
							</section>
						) }
					</div>
					<footer className={ 'nowcrm-workspace__footer' + ( ! config.recurring && step === 2 ? ' nowcrm-workspace__footer--recipients' : '' ) }>
						{ config.recurring ? (
							step === 0 && (
								<>
									<button type="button" className="button button-primary" disabled={ busy || ( ! dirty && ! frameState.dirty ) } onClick={ () => void perform( async () => { await save(); setNotice( __( '草稿已儲存。', 'now-mailer' ) ); } ) }>{ __( '儲存草稿', 'now-mailer' ) }</button>
									{ autosaveFeedback }
								</>
							)
						) : (
							<>
								<button type="button" className="button" disabled={ busy || ( ! dirty && ! frameState.dirty ) } onClick={ () => void perform( async () => { await save(); setNotice( __( '草稿已儲存。', 'now-mailer' ) ); } ) }>{ __( '儲存草稿', 'now-mailer' ) }</button>
								{ autosaveFeedback }
								<div className="nowcrm-workspace__actions">
									{ step > 0 && <button type="button" className="button" disabled={ busy } onClick={ () => goTo( step - 1 ) }>{ __( '上一步', 'now-mailer' ) }</button> }
									{ step < 3
										? <button type="button" className="button button-primary" disabled={ busy } onClick={ () => goTo( step + 1 ) }>{ [ __( '下一步：主旨與設定', 'now-mailer' ), __( '下一步：收件人', 'now-mailer' ), __( '繼續檢查與寄送', 'now-mailer' ) ][ step ] }</button>
										: <button type="button" className="button button-primary" disabled={ busy || ! review?.ready || ! data.sending_enabled || ( timed && ! schedule ) || ( timing === 'range' && scheduleEnd <= schedule ) } onClick={ () => { setError( '' ); setConfirmReady( false ); setDialog( 'confirm' ); } }>{ timed ? __( '確認排程', 'now-mailer' ) : __( '確認寄送', 'now-mailer' ) }</button> }
								</div>
							</>
						) }
					</footer>
				</>
			) : data.state !== 'draft' && (
				<DeliveryReport data={ data } busy={ busy } delivery={ delivery } cancel={ () => { setError( '' ); setDialog( 'cancel' ); } } />
			) }
			{ dialog === 'preview' && (
				<Modal title={ __( '郵件預覽', 'now-mailer' ) } className="nowcrm-preview-modal" onRequestClose={ closePreview }>
					{ previewLoading && <p role="status" className="nowcrm-preview-modal__status">{ __( '正在產生預覽…', 'now-mailer' ) }</p> }
					{ previewError && <p role="alert" className="nowcrm-workspace__message">{ previewError }</p> }
					{ preview && (
						<>
							<div className="nowcrm-workspace__actions">
								<strong>{ preview.subject || '—' }</strong>
								<button type="button" className="button" aria-pressed={ ! mobile } onClick={ () => setMobile( false ) }>{ __( '桌面', 'now-mailer' ) }</button>
							</div>
							<iframe title={ __( '郵件正文預覽', 'now-mailer' ) } sandbox="" srcDoc={ preview.html } className={ mobile ? 'nowcrm-preview--mobile' : '' } />
						</>
					) }
				</Modal>
			) }
			{ dialog === 'template' && draft && (
				<Modal title={ __( '加入電子報範本', 'now-mailer' ) } onRequestClose={ () => { if ( ! busy ) setDialog( null ); } }>
					{ feedback }
					{ templates.length === 0 ? (
						<p className="description">{ __( '尚無已發佈的電子報範本。請先到「電子報範本」發佈後再回來。', 'now-mailer' ) }</p>
					) : (
						<>
							<label className="nowcrm-workspace__field">
								<span>{ __( '已發佈範本', 'now-mailer' ) }</span>
								<select value={ templateId } disabled={ busy } onChange={ ( event ) => setTemplateId( Number( event.target.value ) ) }>
									<option value={ 0 }>{ __( '選擇範本', 'now-mailer' ) }</option>
									{ templates.map( ( template ) => <option key={ template.id } value={ template.id }>{ template.name }</option> ) }
								</select>
							</label>
							{ selectedTemplate ? (
								<>
									<p>{ sprintf( __( '會以「%s」取代對應編輯方式的正文、郵件主旨和預覽文字，並立即儲存草稿。', 'now-mailer' ), selectedTemplate.name ) }</p>
									{ selectedTemplate.mode !== draft.mode && (
										<p className="description">{ sprintf( __( '此範本使用 %s，套用後編輯方式會切換。', 'now-mailer' ), selectedTemplate.mode === 'html' ? 'Raw HTML' : 'Gutenberg' ) }</p>
									) }
									{ ( dirty || frameState.dirty ) && <p className="nowcrm-workspace__message">{ __( '目前有未儲存的變更。套用範本前會先儲存這些變更。', 'now-mailer' ) }</p> }
								</>
							) : <p className="description">{ __( '選擇範本後會顯示套用內容。', 'now-mailer' ) }</p> }
						</>
					) }
					<div className="nowcrm-workspace__actions">
						<button type="button" className="button" disabled={ busy } onClick={ () => setDialog( null ) }>{ __( '取消', 'now-mailer' ) }</button>
						{ templates.length > 0 && (
							<button type="button" className="button button-primary" disabled={ busy || ! selectedTemplate } onClick={ applyTemplate }>{ __( '套用並儲存', 'now-mailer' ) }</button>
						) }
					</div>
				</Modal>
			) }
			{ dialog === 'test' && (
				<Modal title={ __( '寄測試信', 'now-mailer' ) } onRequestClose={ () => { if ( ! busy ) setDialog( null ); } }>
					{ feedback }
					<form onSubmit={ ( event ) => {
						event.preventDefault();
						void perform( async () => {
							await save();
							await request( '/test', 'POST', { email } );
							setDialog( null );
							setNotice( __( '測試信已加入寄送佇列。', 'now-mailer' ) );
						} );
					} }>
						<TextField label={ __( '測試收件地址', 'now-mailer' ) } type="email" value={ email } onChange={ setEmail } />
						<div className="nowcrm-workspace__actions">
							<button type="submit" className="button button-primary" disabled={ busy || ! email }>{ __( '寄出測試信', 'now-mailer' ) }</button>
							<a href={ config.testLogUrl } target="_blank" rel="noreferrer">{ __( '測試信紀錄', 'now-mailer' ) }</a>
						</div>
					</form>
				</Modal>
			) }
			{ dialog === 'confirm' && review && (
				<Modal title={ timed ? __( '確認排程', 'now-mailer' ) : __( '確認寄送', 'now-mailer' ) } onRequestClose={ () => { if ( ! busy ) setDialog( null ); } }>
					{ feedback }
					<p><strong>{ review.count.toLocaleString() }</strong> { __( '位收件人', 'now-mailer' ) } · { timed ? [ schedule, timing === 'range' ? scheduleEnd : '' ].filter( Boolean ).map( ( value ) => value.replace( 'T', ' ' ) ).join( ' – ' ) + ' ' + config.timezone : __( '立即寄送', 'now-mailer' ) }</p>
					<p><label><input type="checkbox" checked={ confirmReady } onChange={ ( e ) => setConfirmReady( e.target.checked ) } /> { __( '我已確認郵件與收件人。', 'now-mailer' ) }</label></p>
					<button type="button" className="button button-primary" disabled={ busy || ! confirmReady } onClick={ submit }>{ timed ? __( '建立寄送排程', 'now-mailer' ) : __( '開始寄送', 'now-mailer' ) }</button>
				</Modal>
			) }
			{ dialog === 'cancel' && (
				<Modal title={ __( '取消這次寄送？', 'now-mailer' ) } onRequestClose={ () => { if ( ! busy ) setDialog( null ); } }>
					{ feedback }
					<p>{ __( '停止等待中的郵件並保留寄送紀錄。', 'now-mailer' ) }</p>
					<button type="button" className="button button-primary" disabled={ busy } onClick={ () => delivery( 'cancel' ) }>{ __( '取消寄送', 'now-mailer' ) }</button>
				</Modal>
			) }
		</div>
	);
}

function RecipientReportPanel( { data }: { data: Report } ) {
	const [ page, setPage ] = useState( 1 );
	const [ filter, setFilter ] = useState( 'all' );
	const [ link, setLink ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ searchDraft, setSearchDraft ] = useState( '' );
	const [ result, setResult ] = useState< ReportRecipientPage | null >( null );
	const [ loading, setLoading ] = useState( false );
	const [ selected, setSelected ] = useState< number[] >( [] );
	const [ allMatching, setAllMatching ] = useState( false );
	const [ tagId, setTagId ] = useState( 0 );
	const [ confirmAction, setConfirmAction ] = useState< ReportAction | null >( null );
	const [ running, setRunning ] = useState( false );
	const [ feedback, setFeedback ] = useState( '' );
	const [ error, setError ] = useState( '' );

	const load = ( nextPage = page ) => {
		setLoading( true );
		setError( '' );
		fetchReportRecipients( { filter, link, search, page: nextPage } )
			.then( ( next ) => {
				setResult( next );
				setSelected( [] );
				if ( tagId === 0 && next.tags.length ) {
					setTagId( Number( next.tags[ 0 ].id ) );
				}
			} )
			.catch( ( reason: unknown ) => setError( messageOf( reason ) || __( '無法載入收件人。', 'now-mailer' ) ) )
			.finally( () => setLoading( false ) );
	};

	useEffect( () => {
		load( page );
	}, [ page, filter, link, search ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const counts = result?.counts ?? {};
	const rows = result?.items ?? [];
	const pageIds = rows.map( ( row ) => row.id );
	const selectedRows = rows.filter( ( row ) => selected.includes( row.id ) );
	const totalSelected = allMatching ? ( result?.total ?? 0 ) : selected.length;
	const canRetry = allMatching ? ( counts.retryable ?? 0 ) > 0 : selectedRows.some( ( row ) => row.retryable );
	const canTag = totalSelected > 0 && tagId > 0;

	const togglePage = ( checked: boolean ) => {
		setAllMatching( false );
		setSelected( checked ? pageIds : [] );
	};

	const perform = async ( action: ReportAction ) => {
		setRunning( true );
		setError( '' );
		setFeedback( '' );

		try {
			let after = 0;
			let upper = 0;
			let done = false;
			let contacts = 0;
			let changed = 0;
			let retried = 0;
			let skipped = 0;
			const reasons: Record< string, number > = {};

			while ( ! done ) {
				const previous = after;
				const payload: Record< string, unknown > = {
					action,
					filter,
					link,
					search,
					all_matching: allMatching,
					job_ids: allMatching ? [] : selected,
					tag_id: tagId,
					after,
					upper,
				};
				const next = await runReportAction( payload );

				contacts += next.contacts ?? 0;
				changed += next.changed ?? 0;
				retried += next.retried ?? 0;
				skipped += next.skipped ?? 0;
				Object.entries( next.reasons ?? {} ).forEach( ( [ reason, count ] ) => {
					reasons[ reason ] = ( reasons[ reason ] ?? 0 ) + count;
				} );
				done = next.done;
				after = next.next_after;
				upper = next.upper ?? upper;

				if ( ! allMatching || after <= 0 ) {
					done = true;
				} else if ( ! Number.isFinite( after ) || after <= previous ) {
					break;
				}
			}

			if ( 'retry' === action ) {
				const skippedText = skipped > 0
					? sprintf(
						/* translators: 1: retried count, 2: skipped count, 3: reason summary. */
						__( '已重新排入 %1$d 封；略過 %2$d 封（%3$s）。', 'now-mailer' ),
						retried,
						skipped,
						Object.entries( reasons ).map( ( [ reason, count ] ) => reason + ': ' + count ).join( ', ' ) || __( '不符合重試條件', 'now-mailer' )
					)
					: sprintf( __( '已重新排入 %1$d 封。', 'now-mailer' ), retried );

				setFeedback( done ? skippedText : skippedText + ' ' + __( '尚有未處理批次，請再次執行。', 'now-mailer' ) );
			} else {
				const message = sprintf( __( '已處理 %1$d 位收件人，實際變更 %2$d 位。', 'now-mailer' ), contacts, changed );
				setFeedback( done ? message : message + ' ' + __( '尚有未處理批次，請再次執行。', 'now-mailer' ) );
			}

			setConfirmAction( null );
			setSelected( [] );
			setAllMatching( false );
			load( page );
		} catch ( reason: unknown ) {
			setError( messageOf( reason ) || __( '批次操作失敗。', 'now-mailer' ) );
		} finally {
			setRunning( false );
		}
	};

	const statusLabel = ( row: ReportRecipient ) => {
		if ( row.delivery_status ) {
			return row.delivery_status;
		}

		const labels: Record< string, string > = {
			queued: __( '等待寄送', 'now-mailer' ),
			sending: __( '處理中', 'now-mailer' ),
			accepted: __( '已交付郵件系統', 'now-mailer' ),
			failed: __( '失敗', 'now-mailer' ),
			unknown: __( '結果不明', 'now-mailer' ),
			suppressed: __( '已抑制', 'now-mailer' ),
			cancelled: __( '已取消', 'now-mailer' ),
		};

		return labels[ row.status ] ?? row.status;
	};

	return (
		<section className="nowcrm-workspace__panel">
			<h2>{ __( '收件人管理', 'now-mailer' ) }</h2>
			<p className="description">{ __( '依原始寄送紀錄篩選與批次操作；不會重新執行受眾條件。', 'now-mailer' ) }</p>
			{ error && <p className="nowcrm-workspace__error" role="alert">{ error }</p> }
			{ feedback && <p role="status">{ feedback }</p> }

			<div className="nowcrm-report-recipients__filters">
				<label>
					<span>{ __( '篩選', 'now-mailer' ) }</span>
					<select value={ filter } onChange={ ( event ) => { setFilter( event.target.value ); setPage( 1 ); setAllMatching( false ); } }>
						{ Object.entries( result?.filters ?? { all: __( '全部收件人', 'now-mailer' ) } ).map( ( [ value, label ] ) => (
							<option key={ value } value={ value }>
								{ label }{ counts[ value ] !== undefined ? ` (${ counts[ value ] })` : '' }
							</option>
						) ) }
					</select>
				</label>
				{ 'link' === filter && (
					<label>
						<span>{ __( '連結', 'now-mailer' ) }</span>
						<select value={ link } onChange={ ( event ) => { setLink( event.target.value ); setPage( 1 ); } }>
							<option value="">{ __( '選擇連結', 'now-mailer' ) }</option>
							{ ( result?.links ?? data.links ).map( ( item ) => (
								<option key={ item.url } value={ item.url }>{ item.url } ({ item.recipients })</option>
							) ) }
						</select>
					</label>
				) }
				<form
					className="nowcrm-report-recipients__search"
					onSubmit={ ( event ) => {
						event.preventDefault();
						setPage( 1 );
						setSearch( searchDraft.trim() );
						setAllMatching( false );
					} }
				>
					<label>
						<span>{ __( '搜尋收件人', 'now-mailer' ) }</span>
						<input
							type="search"
							value={ searchDraft }
							placeholder={ __( '姓名或 Email', 'now-mailer' ) }
							onChange={ ( event ) => setSearchDraft( event.target.value ) }
						/>
					</label>
					<button type="submit" className="button">{ __( '搜尋', 'now-mailer' ) }</button>
					{ search && (
						<button
							type="button"
							className="button"
							onClick={ () => {
								setSearchDraft( '' );
								setSearch( '' );
								setPage( 1 );
							} }
						>
							{ __( '清除', 'now-mailer' ) }
						</button>
					) }
				</form>
			</div>

			<div className="nowcrm-report-recipients__bulk">
				<label>
					<input type="checkbox" checked={ allMatching } onChange={ ( event ) => { setAllMatching( event.target.checked ); setSelected( [] ); } } />
					{ __( '選取全部符合條件的收件人', 'now-mailer' ) }
				</label>
				{ ! allMatching && (
					<label>
						<input
							type="checkbox"
							checked={ pageIds.length > 0 && pageIds.every( ( id ) => selected.includes( id ) ) }
							onChange={ ( event ) => togglePage( event.target.checked ) }
						/>
						{ __( '選取目前頁面', 'now-mailer' ) }
					</label>
				) }
				<span>{ sprintf( __( '已選 %d 位', 'now-mailer' ), totalSelected ) }</span>
			</div>

			<div className="nowcrm-report-recipients__actions">
				<label>
					<span>{ __( '標籤', 'now-mailer' ) }</span>
					<select value={ tagId } onChange={ ( event ) => setTagId( Number( event.target.value ) ) }>
						<option value={ 0 }>{ __( '選擇標籤', 'now-mailer' ) }</option>
						{ ( result?.tags ?? [] ).map( ( tag ) => <option key={ tag.id } value={ tag.id }>{ tag.name }</option> ) }
					</select>
				</label>
				<button type="button" className="button" disabled={ ! canTag || running } onClick={ () => setConfirmAction( 'add_tag' ) }>{ __( '加入標籤', 'now-mailer' ) }</button>
				<button type="button" className="button" disabled={ ! canTag || running } onClick={ () => setConfirmAction( 'remove_tag' ) }>{ __( '移除標籤', 'now-mailer' ) }</button>
				<button type="button" className="button" disabled={ ! canRetry || running } onClick={ () => setConfirmAction( 'retry' ) }>{ __( '重試失敗郵件', 'now-mailer' ) }</button>
				<button type="button" className="button" disabled={ loading || running } onClick={ () => load( page ) }>{ __( '重新整理', 'now-mailer' ) }</button>
			</div>
			<p className="description">{ __( '重試只接受尚未交付給寄送服務的終態失敗；Accepted、Unknown、已抑制與已有 provider 結果的郵件會被略過。', 'now-mailer' ) }</p>

			<table className="widefat striped nowcrm-contacts-table">
				<thead>
					<tr>
						<th scope="col"><span className="screen-reader-text">{ __( '選取', 'now-mailer' ) }</span></th>
						<th scope="col">{ __( '收件人', 'now-mailer' ) }</th>
						<th scope="col">{ __( '寄送狀態', 'now-mailer' ) }</th>
						<th scope="col">{ __( '互動', 'now-mailer' ) }</th>
						<th scope="col">{ __( '可重試', 'now-mailer' ) }</th>
						<th scope="col">{ __( '備註', 'now-mailer' ) }</th>
					</tr>
				</thead>
				<tbody>
					{ rows.map( ( row ) => (
						<tr key={ row.id }>
							<td>
								<input
									type="checkbox"
									aria-label={ sprintf( __( '選取 %s', 'now-mailer' ), row.email ) }
									checked={ allMatching || selected.includes( row.id ) }
									disabled={ allMatching }
									onChange={ ( event ) => setSelected( event.target.checked ? [ ...selected, row.id ] : selected.filter( ( id ) => id !== row.id ) ) }
								/>
							</td>
							<td>
								<strong>{ row.name || row.email }</strong>
								{ row.name && <><br /><span className="description">{ row.email }</span></> }
								{ row.recipient !== row.email && <><br /><span className="description">{ sprintf( __( '原寄送地址：%s', 'now-mailer' ), row.recipient ) }</span></> }
							</td>
							<td>{ statusLabel( row ) }</td>
							<td>
								{ row.opened ? __( '已開信', 'now-mailer' ) : result?.tracking.open ? __( '未開信', 'now-mailer' ) : '—' }
								{ ' · ' }
								{ row.clicked
									? sprintf( __( '已點擊 %d 次', 'now-mailer' ), row.click_count )
									: result?.tracking.click ? __( '未點擊', 'now-mailer' ) : '—' }
							</td>
							<td>{ 'failed' === row.status && '' === row.delivery_status ? __( '可', 'now-mailer' ) : '—' }</td>
							<td>{ row.last_error || '—' }</td>
						</tr>
					) ) }
					{ ! loading && rows.length === 0 && (
						<tr><td colSpan={ 6 }>{ __( '沒有符合條件的收件人。', 'now-mailer' ) }</td></tr>
					) }
				</tbody>
			</table>

			{ loading && <p role="status">{ __( '正在載入收件人…', 'now-mailer' ) }</p> }
			{ result && result.pages > 1 && (
				<div className="nowcrm-report-recipients__pager">
					<button type="button" className="button" disabled={ page <= 1 || loading } onClick={ () => setPage( page - 1 ) }>{ __( '上一頁', 'now-mailer' ) }</button>
					<span>{ page } / { result.pages }</span>
					<button type="button" className="button" disabled={ page >= result.pages || loading } onClick={ () => setPage( page + 1 ) }>{ __( '下一頁', 'now-mailer' ) }</button>
				</div>
			) }

			{ confirmAction && (
				<Modal
					title={ 'retry' === confirmAction ? __( '重試失敗郵件？', 'now-mailer' ) : ( 'add_tag' === confirmAction ? __( '加入標籤？', 'now-mailer' ) : __( '移除標籤？', 'now-mailer' ) ) }
					onRequestClose={ () => { if ( ! running ) setConfirmAction( null ); } }
				>
					<p>
						{ 'retry' === confirmAction
							? sprintf( __( '將重新排入 %d 封可安全重試的失敗郵件。', 'now-mailer' ), allMatching ? ( counts.retryable ?? 0 ) : selectedRows.filter( ( row ) => row.retryable ).length )
							: sprintf( __( '將對 %d 位收件人變更標籤。', 'now-mailer' ), totalSelected ) }
					</p>
					<button type="button" className="button button-primary" disabled={ running } onClick={ () => perform( confirmAction ) }>
						{ running ? __( '處理中…', 'now-mailer' ) : __( '確認', 'now-mailer' ) }
					</button>
				</Modal>
			) }
		</section>
	);
}

function DeliveryReport( { data, busy, delivery, cancel }: { data: Report; busy: boolean; delivery: ( op: Operation ) => void; cancel: () => void } ) {
	const jobs = data.jobs;
	const metrics = data.metrics;
	const cards: Array< [ string, number ] > = [
		[ __( '收件人', 'now-mailer' ), jobs.total ],
		[ __( '等待寄送', 'now-mailer' ), jobs.queued ],
		[ __( '處理中', 'now-mailer' ), jobs.sending ],
		[ __( '已交付郵件系統', 'now-mailer' ), jobs.accepted ],
		[ __( '已抑制', 'now-mailer' ), jobs.suppressed ],
		[ __( '失敗', 'now-mailer' ), jobs.failed ],
		[ __( '結果不明', 'now-mailer' ), jobs.unknown ],
		[ __( '已取消', 'now-mailer' ), jobs.cancelled ],
	];
	const rate = ( value: number ) => jobs.accepted ? ( value / jobs.accepted ).toLocaleString( undefined, { style: 'percent', maximumFractionDigits: 1 } ) : '—';
	return (
		<>
			<section className="nowcrm-workspace__panel">
				<h2>{ __( '寄送進度', 'now-mailer' ) }</h2>
				<p>{ data.subject }</p>
				{ data.schedule && <p>{ __( '排程時間', 'now-mailer' ) } · { data.schedule }{ data.schedule_end && ' – ' + data.schedule_end } { config.timezone }</p> }
				{ data.finished && <p>{ __( '結束時間', 'now-mailer' ) } · { data.finished } { config.timezone }</p> }
				{ jobs.total > 0 && <progress aria-label={ __( '已處理收件人', 'now-mailer' ) } max={ jobs.total } value={ jobs.total - jobs.queued - jobs.sending } /> }
				<dl className="nowcrm-workspace__stats">
					{ cards.map( ( [ label, value ] ) => <div key={ label }><dt>{ label }</dt><dd>{ value.toLocaleString() }</dd></div> ) }
				</dl>
				{ data.state === 'paused' && jobs.sending > 0 && <p className="description">{ __( '處理中的郵件可能仍會完成交付。', 'now-mailer' ) }</p> }
				<div className="nowcrm-workspace__actions">
					{ data.state === 'scheduled' && <button type="button" className="button" disabled={ busy } onClick={ () => delivery( 'unschedule' ) }>{ __( '取消排程並回到草稿', 'now-mailer' ) }</button> }
					{ data.state === 'sending' && <button type="button" className="button" disabled={ busy } onClick={ () => delivery( 'pause' ) }>{ __( '暫停寄送', 'now-mailer' ) }</button> }
					{ data.state === 'paused' && <button type="button" className="button button-primary" disabled={ busy || ! data.sending_enabled } onClick={ () => delivery( 'resume' ) }>{ __( '繼續寄送', 'now-mailer' ) }</button> }
					{ ( data.state === 'scheduled' || data.state === 'paused' ) && <button type="button" className="button" disabled={ busy } onClick={ cancel }>{ __( '取消寄送', 'now-mailer' ) }</button> }
					<a href={ config.emailLogUrl }>{ __( '查看收件人寄送紀錄', 'now-mailer' ) }</a>
				</div>
			</section>
			<RecipientReportPanel data={ data } />
			{ data.variants && (
				<section className="nowcrm-workspace__panel">
					<h2>{ __( '主旨 A／B 結果', 'now-mailer' ) }</h2>
					<p className="description">{ __( '依寄送時固定的分組統計。系統不會自動選出優勝版本。', 'now-mailer' ) }</p>
					<table className="widefat striped">
						<thead>
							<tr>
								<th scope="col">{ __( '版本', 'now-mailer' ) }</th>
								<th scope="col">{ __( '主旨', 'now-mailer' ) }</th>
								<th scope="col">{ __( '已交付', 'now-mailer' ) }</th>
								<th scope="col">{ __( '開信', 'now-mailer' ) }</th>
								<th scope="col">{ __( '點擊', 'now-mailer' ) }</th>
								<th scope="col">{ __( '取消訂閱', 'now-mailer' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ ( [ 'a', 'b' ] as const ).map( ( key ) => {
								const variant = data.variants![ key ];
								const share = ( value: number ) => variant.accepted ? value.toLocaleString( undefined, { style: 'percent', maximumFractionDigits: 1 } ) : '—';
								return (
									<tr key={ key }>
										<th scope="row">{ key.toUpperCase() }</th>
										<td>{ variant.subject || '—' }</td>
										<td>{ variant.accepted.toLocaleString() }</td>
										<td>{ variant.opened.toLocaleString() } · { share( variant.opened ) }</td>
										<td>{ variant.clicked.toLocaleString() } · { share( variant.clicked ) }</td>
										<td>{ variant.unsubscribed.toLocaleString() } · { share( variant.unsubscribed ) }</td>
									</tr>
								);
							} ) }
						</tbody>
					</table>
				</section>
			) }
			<section className="nowcrm-workspace__panel">
				<h2>{ __( '互動與退信', 'now-mailer' ) }</h2>
				<dl className="nowcrm-workspace__stats">
					<div><dt>{ __( '開信', 'now-mailer' ) }</dt><dd>{ metrics.opened.toLocaleString() } <small>{ rate( metrics.opened ) }</small></dd></div>
					<div><dt>{ __( '點擊', 'now-mailer' ) }</dt><dd>{ metrics.clicked.toLocaleString() } <small>{ rate( metrics.clicked ) }</small></dd></div>
					<div><dt>{ __( '退訂', 'now-mailer' ) }</dt><dd>{ metrics.unsubscribe.toLocaleString() }</dd></div>
					<div><dt>{ __( '退信', 'now-mailer' ) }</dt><dd>{ metrics.bounce.toLocaleString() }</dd></div>
					<div><dt>{ __( '檢舉', 'now-mailer' ) }</dt><dd>{ metrics.complaint.toLocaleString() }</dd></div>
				</dl>
				<p className="description">{ __( '開信數依追蹤像素請求計算，包含郵件服務的圖片預載。', 'now-mailer' ) }</p>
				{ data.links.length > 0 && (
					<table className="widefat">
						<caption>{ __( '點擊最多的連結', 'now-mailer' ) }</caption>
						<thead><tr><th scope="col">{ __( '連結', 'now-mailer' ) }</th><th scope="col">{ __( '點擊人數', 'now-mailer' ) }</th></tr></thead>
						<tbody>{ data.links.map( ( link ) => <tr key={ link.url }><td><a href={ link.url } target="_blank" rel="noreferrer">{ link.url }</a></td><td>{ link.recipients.toLocaleString() }</td></tr> ) }</tbody>
					</table>
				) }
			</section>
		</>
	);
}

const root = document.getElementById( 'nowcrm-campaign-workspace' );
if ( root ) {
	createRoot( root ).render( <WorkspaceApp /> );
}
