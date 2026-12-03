/**
 * Board interactions (Interactivity API).
 *
 * The server renders the board; this module only adds behaviour:
 *   - drag a card onto a column (columns light up only if the workflow allows the move)
 *   - or pick a status in a card's "Move to" menu (keyboard friendly)
 * Either way we POST to the REST API, then ask the Interactivity Router to fetch the page
 * again and swap in the fresh board. The server stays the single source of truth, so we
 * never have to keep a client-side copy of the board in sync.
 */
import { store, getContext, withSyncEvent } from '@wordpress/interactivity';

const { state, actions } = store( 'ticketforge/board', {
	state: {
		/**
		 * True once this script runs. The server can't evaluate this getter (it only knows
		 * the state PHP passed), so the `is-hydrated` class appears only after hydration:
		 * end-to-end tests wait for it before dragging, and CSS can use it too.
		 *
		 * @return {boolean} Always true in the browser.
		 */
		get isHydrated() {
			return true;
		},

		/**
		 * Is the column under the pointer a valid target for the card being dragged?
		 *
		 * @return {boolean} Whether the drop is allowed.
		 */
		get isDropTarget() {
			const { status } = getContext();
			const drag = state.dragging;
			return (
				!! drag &&
				drag.from !== status &&
				( state.transitions[ drag.from ] || [] ).includes( status )
			);
		},

		/**
		 * Is this card waiting for the server?
		 *
		 * @return {boolean} Whether the card is being moved.
		 */
		get isMoving() {
			return state.movingKey === getContext().key;
		},
	},

	actions: {
		// withSyncEvent: these handlers use the event synchronously (dataTransfer,
		// preventDefault), so the Interactivity API must not defer them.
		dragStart: withSyncEvent( ( event ) => {
			const { key, status } = getContext(); // The card's own context.
			state.dragging = { key, from: status };
			event.dataTransfer.effectAllowed = 'move';
			event.dataTransfer.setData( 'text/plain', key );
		} ),

		dragEnd() {
			state.dragging = null;
		},

		dragOver: withSyncEvent( ( event ) => {
			if ( state.isDropTarget ) {
				event.preventDefault(); // Allows the drop.
				event.dataTransfer.dropEffect = 'move';
			}
		} ),

		drop: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const { status } = getContext();
			const drag = state.dragging;
			state.dragging = null;
			if ( drag && drag.from !== status ) {
				yield actions.transition( drag.key, status );
			}
		} ),

		*moveWithSelect( event ) {
			const to = event.target.value;
			if ( to ) {
				yield actions.transition( getContext().key, to );
			}
		},

		// With JavaScript the select moves the card; the form's submit is a no-JS fallback.
		moveWithForm: withSyncEvent( ( event ) => {
			event.preventDefault();
		} ),

		*transition( key, to ) {
			state.error = '';
			state.movingKey = key;
			try {
				const response = yield fetch(
					`${ state.restRoot }tickets/${ encodeURIComponent(
						key
					) }/transition`,
					{
						method: 'POST',
						credentials: 'same-origin',
						headers: {
							'Content-Type': 'application/json',
							'X-WP-Nonce': state.nonce,
						},
						body: JSON.stringify( { status: to } ),
					}
				);
				if ( ! response.ok ) {
					const body = yield response.json();
					state.error = body?.message || state.genericError;
					return;
				}
				// Re-render the board from the server, without a full page reload.
				const router =
					yield import( '@wordpress/interactivity-router' );
				yield router.actions.navigate( window.location.href, {
					force: true,
					replace: true,
				} );
			} catch {
				state.error = state.genericError;
			} finally {
				state.movingKey = '';
			}
		},
	},
} );
