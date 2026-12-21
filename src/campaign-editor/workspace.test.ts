/**
 * Integration checks for the campaign workspace autosave races.
 *
 * Runs the production bundle (assets/build/campaign-editor.js, rebuilt by
 * `npm run test:unit`) in jsdom against the inline wp/REST fixture below.
 * A minimal fake clock replaces window.setTimeout, so the 5s autosave
 * debounce is deterministic. All scenarios use the recurring workspace at
 * the 設定 tab, where RecipientStep, SettingsStep (寄件者名稱) and the
 * schedule section are all mounted.
 *
 * Run with `npm run test:unit`.
 */

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { describe, it } from 'node:test';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';

const here = dirname( fileURLToPath( import.meta.url ) );
const bundleCode = readFileSync( resolve( here, '../../assets/build/campaign-editor.js' ), 'utf8' );

type Audience = { scope: string; include: unknown[]; exclude: unknown[]; segment?: unknown; filters?: { version: 1; groups: unknown[][] } };
type CallEntry = { method: string; suffix: string; data: Record< string, unknown > | undefined };
type Hold = { arrived: Promise< void >; release: () => void };
type Controller = {
	callsTo: ( method: string, suffix: string ) => CallEntry[];
	holdNextPutDraft: () => Hold;
	revision: () => string;
	scheduleRevision: () => string;
	mutateScheduleExternally: ( patch?: Partial< { frequency: string; time: string; day: string; auto_send: boolean; status: string } > ) => void;
	audienceError: () => string;
	scheduleSaves: () => Array< Record< string, unknown > >;
	scheduleActions: () => Array< Record< string, unknown > >;
};
type ReactRuntime = {
	act: ( run: () => Promise< void > ) => Promise< void >;
	element: Record< string, unknown >;
	jsxRuntime: Record< string, unknown >;
};

function clone< T >( value: T ): T {
	return value === undefined ? value : ( JSON.parse( JSON.stringify( value ) ) as T );
}

function audienceValid( audience: Audience ): boolean {
	if ( audience.scope === 'all' ) return true;
	if ( audience.scope === 'rules' ) return audience.include.length > 0;
	if ( audience.scope === 'segments' ) return audience.segment !== undefined && audience.segment !== 0 && audience.segment !== '';
	return !!( audience.filters && audience.filters.groups.length > 0 );
}

/** Inline wp/REST fixture mirroring the workspace contract (see assertions). */
type ReportJobs = Record< 'total' | 'queued' | 'sending' | 'accepted' | 'suppressed' | 'failed' | 'unknown' | 'cancelled', number >;

function installFixture( win: Record< string, unknown >, runtime: ReactRuntime, opts: { audience?: Audience; audienceError?: string; reportJobs?: ReportJobs } ): Controller { 
	const state = {
		counter: 1,
		scheduleCounter: 1,
		audienceError: opts.audienceError || '',
		draft: {
			title: 'Fixture', subject: 'Fixture subject', preheader: '', mode: 'html', blocks: '', html: '<p>Hello</p>',
			from_name: 'Fixture sender', from_address: 'sender@example.test', reply_to: '', footer_text: '',
			audience: opts.audience || { scope: 'rules', include: [], exclude: [] },
			ab: { enabled: false, subject_b: '' }, tracking: { open: true, click: true },
			utm: { enabled: false, source: '', medium: '', campaign: '', term: '', content: '' },
			design: { body: '', content: '', heading: '', text: '', link: '' },
		},
		recurring: {
			campaign_id: 42, is_draft: true, is_child: false, schedule_revision: 'srev-1',
			recurring: { status: 'active', enabled: true, frequency: 'weekly', time: '09:00', day: 'mon', auto_send: false, next_run_at: '', last_run_at: '', error: '', schedule_revision: 'srev-1', next_run_label: '', last_run_label: '', child_count: 0, last_child: null },
			children: [], child_count: 0,
		} as { schedule_revision: string; recurring: { frequency: string; time: string; day: string; auto_send: boolean; status: string; enabled: boolean; schedule_revision: string }; [ key: string]: unknown },
		scheduleSaves: [] as Array< Record< string, unknown > >,
		scheduleActions: [] as Array< Record< string, unknown > >,
	};
	const calls: CallEntry[] = [];
	const holds: Array< { promise: Promise< void >; arrive: () => void } > = [];
	const revision = () => 'rev-' + state.counter;
	const scheduleRevision = () => 'srev-' + state.scheduleCounter;
	const syncScheduleRevision = () => {
		const token = scheduleRevision();
		state.recurring.schedule_revision = token;
		state.recurring.recurring.schedule_revision = token;
	};
	const stale = { code: 'nowcrm_stale_revision', status: 409, message: '草稿已由其他操作更新，請重新載入。' };
	const staleSchedule = { code: 'nowcrm_schedule_changed', status: 409, message: '排程已變更，請重新載入後再操作。' };

	const workspace = () => opts.reportJobs ? ( {
		title: state.draft.title, status_label: '已寄送', sending_enabled: true, tracking_enabled: true,
		state: 'sent', subject: 'Report subject', schedule: '', schedule_end: '', links: [], finished: '',
		jobs: clone( opts.reportJobs ),
		metrics: { opened: 0, clicked: 0, bounce: 0, complaint: 0, unsubscribe: 0 },
	} ) : ( {
		title: state.draft.title, status_label: '草稿', sending_enabled: true, tracking_enabled: true,
		state: 'draft', draft: clone( state.draft ), revision: revision(),
		lists: [ { id: 1, name: 'List A' } ], tags: [ { id: 2, name: 'Tag B' } ],
		segments: [ { ref: 'seg-1', name: 'Segment 1', is_system: false } ], advanced: null, templates: [],
		...( state.audienceError ? { audience_error: state.audienceError } : {} ),
	} );

	function handle( method: string, suffix: string, data: Record< string, unknown > | undefined ): unknown {
		if ( method === 'GET' && suffix === '' ) return workspace();
		if ( method === 'PUT' && suffix === '' ) {
			if ( ! data || data.revision !== revision() ) throw stale;
			assert.equal( data.allow_partial, true );
			const draft = data.draft as typeof state.draft;
			state.draft = clone( draft );
			if ( ! audienceValid( draft.audience ) ) {
				state.audienceError = '收件人條件不完整，尚未選出任何收件人。';
				return workspace(); // partial: same revision, audience_error set
			}
			if ( !( state.audienceError && data.audience_edited !== true ) ) state.audienceError = '';
			state.counter += 1;
			return workspace();
		}
		if ( method === 'GET' && suffix === '/recurring' ) return clone( state.recurring );
		if ( method === 'PUT' && suffix === '/recurring' ) {
			if ( ! data || data.revision !== revision() ) throw stale;
			if ( data.schedule_revision !== scheduleRevision() ) throw staleSchedule;
			if ( state.audienceError ) throw { code: 'nowcrm_audience_incomplete', status: 409, message: '請先修正收件人條件，再儲存排程。' };
			state.recurring.recurring.frequency = data.frequency as string;
			state.recurring.recurring.time = data.time as string;
			state.recurring.recurring.day = data.day as string;
			state.recurring.recurring.auto_send = data.auto_send as boolean;
			state.scheduleCounter += 1;
			syncScheduleRevision();
			state.scheduleSaves.push( clone( data ) );
			return clone( state.recurring );
		}
		if ( method === 'POST' && suffix === '/recurring' ) {
			if ( ! data ) throw staleSchedule;
			if ( ( data.op === 'resume' || data.op === 'generate' ) && data.revision !== revision() ) throw stale;
			if ( data.schedule_revision !== scheduleRevision() ) throw staleSchedule;
			if ( data.op === 'pause' ) {
				state.recurring.recurring.status = 'paused';
				state.recurring.recurring.enabled = true;
			} else if ( data.op === 'resume' ) {
				state.recurring.recurring.status = 'active';
				state.recurring.recurring.enabled = true;
			} else if ( data.op === 'disable' ) {
				state.recurring.recurring.status = 'inactive';
				state.recurring.recurring.enabled = false;
			}
			state.scheduleCounter += 1;
			syncScheduleRevision();
			state.scheduleActions.push( clone( data ) );
			return clone( state.recurring );
		}
		if ( method === 'GET' && suffix === '/report-recipients' ) return { total: 0, page: 1, per_page: 20, items: [], counts: { retryable: 0 }, tags: [] };
		if ( method === 'POST' && suffix === '/preview' ) return { html: '<p>Preview</p>', subject: state.draft.subject };
		if ( method === 'POST' && suffix === '/recipients' ) {
			return data?.count_only ? { count: 1 } : { count: 0, page: 1, per_page: 20, recipients: [] };
		}
		throw { code: 'nowcrm_fixture_unhandled', status: 404, message: 'No fixture route for ' + method + ' ' + suffix };
	}

	async function apiFetch( request: { url: string; method?: string; data?: Record< string, unknown > } ): Promise< unknown > {
		const method = ( request.method || 'GET' ).toUpperCase();
		let route = request.url;
		try {
			const parsed = new URL( request.url, 'https://fixture.invalid' );
			route = parsed.searchParams.get( 'rest_route' ) || parsed.pathname;
		} catch { /* keep raw url */ }
		const at = route.indexOf( '/campaigns/42' );
		const suffix = at >= 0 ? route.slice( at + '/campaigns/42'.length ) : route;
		calls.push( { method, suffix, data: clone( request.data ) } );
		if ( method === 'PUT' && suffix === '' && holds.length > 0 ) {
			const hold = holds.shift()!;
			hold.arrive();
			await hold.promise;
		}
		return handle( method, suffix, request.data );
	}

	const nullComponent = () => null;
	win.wp = {
		apiFetch,
		element: runtime.element,
		i18n: {
			__: ( text: string ) => text,
			sprintf: ( format: string, ...args: unknown[] ) => {
				let i = 0;
				return format.replace( /%(\d+)\$([sd%])|%([sd%])/g, ( _m, pos: string | undefined, type: string | undefined, bare: string | undefined ) => {
					const kind = type || bare || 's';
					if ( kind === '%' ) return '%';
					const value = pos ? args[ Number( pos ) - 1 ] : args[ i++ ];
					return kind === 'd' ? String( Math.trunc( Number( value ) || 0 ) ) : String( value ?? '' );
				} );
			},
		},
		components: {
			Button: nullComponent, Modal: nullComponent, CheckboxControl: nullComponent,
			ComboboxControl: nullComponent, SearchControl: nullComponent, SelectControl: nullComponent,
			Spinner: nullComponent, TextControl: nullComponent,
		},
	};
	win.ReactJSXRuntime = runtime.jsxRuntime;
	win.nowcrmCampaignWorkspace = {
		endpoint: 'https://example.test/wp-json/nowcrm/v1/campaigns/42',
		filterEndpoint: 'https://example.test/wp-json/nowcrm/v1/recipient-options',
		nonce: 'fixture-nonce', listUrl: 'https://example.test/', listLabel: '← 電子報',
		recurring: true, tab: 'settings', emailLogUrl: 'https://example.test/', testLogUrl: 'https://example.test/',
		currentEmail: 'editor@example.test', timezone: 'Asia/Taipei', contentFrameUrl: 'about:blank',
		campaignId: 42, codeEditor: null, recurringActions: null,
	};

	return {
		callsTo: ( method, suffix ) => calls.filter( ( entry ) => entry.method === method && entry.suffix === suffix ),
		revision,
		scheduleRevision,
		mutateScheduleExternally: ( patch = {} ) => {
			Object.assign( state.recurring.recurring, patch );
			state.scheduleCounter += 1;
			syncScheduleRevision();
		},
		audienceError: () => state.audienceError,
		scheduleSaves: () => clone( state.scheduleSaves ),
		scheduleActions: () => clone( state.scheduleActions ),
		holdNextPutDraft: () => {
			const gate = Promise.withResolvers< void >();
			const arrived = Promise.withResolvers< void >();
			holds.push( { promise: gate.promise, arrive: arrived.resolve } );
			return { arrived: arrived.promise, release: gate.resolve };
		},
	};
}

let runtimePromise: Promise< ReactRuntime > | undefined;

function loadRuntime(): Promise< ReactRuntime > {
	runtimePromise ??= ( async (): Promise< ReactRuntime > => {
		// Dynamic import: react-dom/client must load only after boot() has
		// installed the jsdom window/document globals, so a static import
		// (evaluated before any test body runs) cannot work here.
		const react = await import( 'react' );
		const client = await import( 'react-dom/client' );
		const jsx = await import( 'react/jsx-runtime' );
		return {
			act: react.act as ReactRuntime[ 'act' ],
			element: { ...react, createRoot: client.createRoot },
			jsxRuntime: { ...jsx },
		};
	} )();
	return runtimePromise;
}

let activeAct: ReactRuntime[ 'act' ] | undefined;

async function flush() {
	assert.ok( activeAct, 'boot() must run first' );
	await activeAct( async () => {} );
	await activeAct( async () => {} );
}

interface Clock {
	setTimeout: ( run: () => void, ms?: number ) => number;
	clearTimeout: ( id: number ) => void;
	tick: ( ms: number ) => void;
}

function fakeClock(): Clock {
	let now = 0;
	let seq = 0;
	const timers = new Map< number, { due: number; run: () => void } >();
	return {
		setTimeout: ( run: () => void, ms = 0 ) => {
			const id = ++seq;
			timers.set( id, { due: now + Math.max( 0, ms ), run } );
			return id;
		},
		clearTimeout: ( id: number ) => {
			timers.delete( id );
		},
		tick: ( ms: number ) => {
			const target = now + ms;
			for ( ;; ) {
				let earliest: { id: number; due: number; run: () => void } | undefined;
				for ( const [ id, timer ] of timers ) {
					if ( timer.due <= target && ( ! earliest || timer.due < earliest.due ) ) earliest = { id, ...timer };
				}
				if ( ! earliest ) break;
				timers.delete( earliest.id );
				now = earliest.due;
				earliest.run();
			}
			now = target;
		},
	};
}

async function boot( opts: { audience?: Audience; audienceError?: string; reportJobs?: ReportJobs } = {} ) { 
	const dom = new JSDOM( '<!doctype html><div id="nowcrm-campaign-workspace"></div>', {
		url: 'https://example.test/wp-admin/admin.php?page=nowcrm-campaign', runScripts: 'dangerously', pretendToBeVisual: true,
	} );
	const win = dom.window as unknown as Record< string, unknown > & { eval: ( code: string ) => void; document: Document; close: () => void };
	const globals = globalThis as Record< string, unknown >;
	// Node's global navigator is getter-only; leave it alone (the jsdom
	// window realm still exposes its own navigator to the bundle).
	const saved = { window: globals.window, document: globals.document, actEnv: globals.IS_REACT_ACT_ENVIRONMENT };
	globals.window = win;
	globals.document = win.document;
	globals.IS_REACT_ACT_ENVIRONMENT = true;

	const runtime = await loadRuntime();
	activeAct = runtime.act;
	win.IS_REACT_ACT_ENVIRONMENT = true;

	const clock = fakeClock();
	win.setTimeout = clock.setTimeout;
	win.clearTimeout = clock.clearTimeout;
	win.setInterval = () => 0;
	win.clearInterval = () => {};

	const controller = installFixture( win, runtime, opts );
	await runtime.act( async () => {
		win.eval( bundleCode );
	} );
	await flush();

	const cleanup = () => {
		activeAct = undefined;
		for ( const [ key, value ] of Object.entries( saved ) ) {
			const name = key === 'actEnv' ? 'IS_REACT_ACT_ENVIRONMENT' : key;
			if ( value === undefined ) delete globals[ name ];
			else globals[ name ] = value;
		}
		dom.window.close();
	};
	return { win, doc: win.document, clock, controller, cleanup };
}

async function advance( clock: Clock, ms: number ) {
	await activeAct!( async () => {
		clock.tick( ms );
	} );
	await flush();
}

async function typeInto( win: Record< string, unknown >, input: HTMLInputElement, value: string ) {
	const jsdomWindow = win as unknown as InstanceType< typeof JSDOM >[ 'window' ];
	const setter = Object.getOwnPropertyDescriptor( jsdomWindow.HTMLInputElement.prototype, 'value' )?.set;
	assert.ok( setter, 'input value setter unavailable' );
	await activeAct!( async () => {
		setter.call( input, value );
		input.dispatchEvent( new jsdomWindow.InputEvent( 'input', { bubbles: true } ) );
	} );
	await flush();
}

function inputByLabel( doc: Document, labelText: string ): HTMLInputElement {
	const label = [ ...doc.querySelectorAll( 'label' ) ].find( ( node ) => node.textContent?.includes( labelText ) );
	const input = label?.querySelector( 'input' );
	assert.ok( input, 'no input under label containing "' + labelText + '"' );
	return input as HTMLInputElement;
}

function draftPuts( controller: Controller ) {
	return controller.callsTo( 'PUT', '' ).map( ( entry ) => entry.data as { draft: { from_name: string; audience: Audience }; revision: string; allow_partial?: boolean; audience_edited?: boolean } );
}

async function chooseAllSubscribers( doc: Document ) {
	const label = [ ...doc.querySelectorAll( 'label' ) ].find( ( node ) => node.textContent?.includes( '所有已訂閱' ) );
	const radio = label?.querySelector( 'input[type="radio"]' ) as HTMLInputElement | undefined;
	assert.ok( radio, 'all-subscribers radio rendered' );
	await activeAct!( async () => {
		radio!.click();
	} );
	await flush();
}

async function submitSchedule( doc: Document ) {
	const button = [ ...doc.querySelectorAll( 'button' ) ].find( ( node ) => node.textContent?.includes( '儲存排程' ) );
	assert.ok( button, 'schedule button rendered' );
	await activeAct!( async () => {
		( button as HTMLElement ).click();
	} );
	await flush();
}

describe( 'campaign workspace autosave races', () => {
	it( 'held autosave answered same-revision + audience_error after a rules-to-all edit; newest edit then saves automatically with no concurrent PUT meanwhile', async () => {
		const { win, doc, clock, controller, cleanup } = await boot();
		try {
			const hold = controller.holdNextPutDraft();
			await typeInto( win, inputByLabel( doc, '寄件者名稱' ), 'First sender' );
			await advance( clock, 5000 );
			assert.equal( draftPuts( controller ).length, 1, 'first autosave PUT issued before awaiting its arrival' );
			await hold.arrived;

			await chooseAllSubscribers( doc );
			await advance( clock, 5000 );
			assert.equal( draftPuts( controller ).length, 1, 'no concurrent PUT while the first is held' );

			await activeAct!( async () => {
				hold.release();
			} );
			await flush();
			assert.equal( controller.revision(), 'rev-1', 'partial answer keeps the same revision' );
			assert.ok( controller.audienceError(), 'partial answer carries audience_error' );

			await advance( clock, 5000 );
			const puts = draftPuts( controller );
			assert.equal( puts.length, 2, 'newest edit saves automatically, no third edit needed' );
			assert.equal( puts[ 1 ].draft.from_name, 'First sender' );
			assert.equal( puts[ 1 ].draft.audience.scope, 'all' );
			assert.equal( puts[ 1 ].revision, 'rev-1' );
			assert.equal( puts[ 1 ].audience_edited, true );
			assert.equal( controller.revision(), 'rev-2' );
			assert.equal( controller.audienceError(), '' );
		} finally {
			cleanup();
		}
	} );

	it( 'schedule save during a pending autosave waits, flushes the newest draft, and schedules with its revision', async () => {
		const { win, doc, clock, controller, cleanup } = await boot( {
			audience: { scope: 'rules', include: [ { list: 1, tag: 0, segment: 0 } ], exclude: [] },
		} );
		try {
			const hold = controller.holdNextPutDraft();
			await typeInto( win, inputByLabel( doc, '寄件者名稱' ), 'First sender' );
			await advance( clock, 5000 );
			assert.equal( draftPuts( controller ).length, 1 );
			await hold.arrived;
			await typeInto( win, inputByLabel( doc, '寄件者名稱' ), 'Second sender' );

			await submitSchedule( doc );
			assert.equal( controller.callsTo( 'PUT', '/recurring' ).length, 0, 'schedule waits for the pending autosave' );

			await activeAct!( async () => {
				hold.release();
			} );
			await flush();
			await advance( clock, 5000 );

			const puts = draftPuts( controller );
			assert.deepEqual( puts.map( ( entry ) => entry.draft.from_name ), [ 'First sender', 'Second sender' ] );
			assert.equal( puts[ 1 ].revision, 'rev-2' );
			const saves = controller.scheduleSaves();
			assert.equal( saves.length, 1 );
			assert.equal( saves[ 0 ].revision, 'rev-3', 'schedule uses the newest draft revision' );
			assert.equal( saves[ 0 ].schedule_revision, 'srev-1', 'schedule sends its loaded schedule_revision' );
		} finally {
			cleanup();
		}
	} );

	it( 'schedule save on a partial draft sends no recurring PUT', async () => {
		const { win, doc, clock, controller, cleanup } = await boot();
		try {
			const hold = controller.holdNextPutDraft();
			await typeInto( win, inputByLabel( doc, '寄件者名稱' ), 'Partial sender' );
			await advance( clock, 5000 );
			assert.equal( draftPuts( controller ).length, 1 );
			await hold.arrived;

			await submitSchedule( doc );
			await activeAct!( async () => {
				hold.release();
			} );
			await flush();
			await advance( clock, 5000 );

			assert.equal( controller.callsTo( 'PUT', '/recurring' ).length, 0 );
			assert.equal( controller.scheduleSaves().length, 0 );
			assert.ok( controller.audienceError() );
		} finally {
			cleanup();
		}
	} );

	it( 'report outcome: unknown results outrank failures and are labelled as needing confirmation', async () => {
		const jobs: ReportJobs = { total: 4, queued: 0, sending: 0, accepted: 2, suppressed: 0, failed: 1, unknown: 1, cancelled: 0 };
		const { doc, cleanup } = await boot( { reportJobs: jobs } );
		try {
			assert.match( doc.body.textContent || '', /有結果待確認/ );
			assert.doesNotMatch( doc.body.textContent || '', /部分失敗/ );
			assert.match( doc.body.textContent || '', /結果不明/ );
		} finally {
			cleanup();
		}
	} );

	it( 'report outcome: a clean terminal report reads as complete with split counts unchanged', async () => {
		const jobs: ReportJobs = { total: 3, queued: 0, sending: 0, accepted: 3, suppressed: 0, failed: 0, unknown: 0, cancelled: 0 };
		const { doc, cleanup } = await boot( { reportJobs: jobs } );
		try {
			assert.match( doc.body.textContent || '', /處理完成/ );
			assert.doesNotMatch( doc.body.textContent || '', /有結果待確認/ );
			assert.match( doc.body.textContent || '', /只表示郵件系統接受/ );
		} finally {
			cleanup();
		}
	} );

	it( 'persisted audience_error survives an unrelated edit and clears only on an explicit audience edit', async () => {
		const { win, doc, clock, controller, cleanup } = await boot( {
			audienceError: '收件人條件不完整，尚未選出任何收件人。',
		} );
		try {
			assert.match( doc.body.textContent || '', /收件人條件尚未儲存/ );

			await typeInto( win, inputByLabel( doc, '寄件者名稱' ), 'Unrelated sender' );
			await advance( clock, 5000 );
			assert.equal( draftPuts( controller ).length, 1 );
			assert.notEqual( draftPuts( controller )[ 0 ].audience_edited, true );
			assert.ok( controller.audienceError(), 'unrelated edit must not clear the persisted marker' );
			assert.match( doc.body.textContent || '', /收件人條件尚未儲存/ );

			await chooseAllSubscribers( doc );
			await advance( clock, 5000 );
			const puts = draftPuts( controller );
			assert.equal( puts.length, 2 );
			assert.equal( puts[ 1 ].audience_edited, true );
			assert.equal( puts[ 1 ].draft.audience.scope, 'all' );
			assert.equal( controller.audienceError(), '' );
			assert.doesNotMatch( doc.body.textContent || '', /收件人條件尚未儲存/ );
		} finally {
			cleanup();
		}
	} );

	it( 'schedule save and status actions send schedule_revision and reject stale cross-tab writes', async () => {
		const { doc, controller, cleanup } = await boot( {
			audience: { scope: 'rules', include: [ { list: 1, tag: 0, segment: 0 } ], exclude: [] },
		} );
		try {
			// Another tab updates the schedule while this tab keeps srev-1.
			controller.mutateScheduleExternally( { time: '11:30' } );
			assert.equal( controller.scheduleRevision(), 'srev-2' );

			await submitSchedule( doc );
			const puts = controller.callsTo( 'PUT', '/recurring' );
			assert.equal( puts.length, 1 );
			assert.equal( puts[ 0 ].data?.schedule_revision, 'srev-1' );
			assert.equal( controller.scheduleSaves().length, 0, 'stale schedule save must be rejected' );
			assert.match( doc.body.textContent || '', /排程已變更/ );

			const pauseButton = [ ...doc.querySelectorAll( 'button' ) ].find( ( node ) => node.textContent?.trim() === '暫停' );
			assert.ok( pauseButton, 'pause button rendered' );
			await activeAct!( async () => {
				( pauseButton as HTMLElement ).click();
			} );
			await flush();

			const posts = controller.callsTo( 'POST', '/recurring' );
			assert.equal( posts.length, 1 );
			assert.equal( posts[ 0 ].data?.op, 'pause' );
			assert.equal( posts[ 0 ].data?.schedule_revision, 'srev-1' );
			assert.equal( controller.scheduleActions().length, 0, 'stale pause must be rejected' );
		} finally {
			cleanup();
		}
	} );
} );
