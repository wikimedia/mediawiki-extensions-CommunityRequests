<template>
	<cdx-message
		v-if="translatableNodeCount"
		class="ext-communityrequests-mint"
		allow-user-dismiss
		:icon="cdxIconRobot"
	>
		{{ $i18n( 'communityrequests-translation-translatable', userLanguageName ).text() }}
		<p>
			<cdx-toggle-switch
				v-model="enabled"
				@update:model-value="onToggle"
			>
				<span v-i18n-html:communityrequests-translation-switch>
				</span>
			</cdx-toggle-switch>
		</p>
		<div v-if="enabled && inProgress">
			<cdx-progress-bar aria-hidden="true"></cdx-progress-bar>
			{{ $i18n( 'communityrequests-translation-progress' )
				.params( [ translatedNodeCount, translatableNodeCount ] )
				.text() }}
		</div>
		<div v-if="enabled && errorText" class="wishlist-translation-errors">
			<strong>{{ $i18n( 'communityrequests-translation-errors' ).text() }}</strong>
			{{ errorText }}
		</div>
	</cdx-message>
</template>

<script>
const { ref, computed, defineComponent, onMounted } = require( 'vue' );
const { CdxMessage, CdxProgressBar, CdxToggleSwitch } = require( '../codex.js' );
const { cdxIconRobot } = require( './icons.json' );
const storage = require( 'mediawiki.storage' ).local;
const storageName = 'wishlist-intake-translation-enabled';
const requestTimeoutMs = 30000;

module.exports = exports = defineComponent( {
	name: 'TranslationBanner',
	components: {
		CdxMessage,
		CdxProgressBar,
		CdxToggleSwitch
	},
	props: {
		targetLang: { type: String, default: '' },
		targetLangDir: { type: String, default: 'ltr' }
	},
	setup( props ) {
		// Reactive properties

		const enabled = ref( storage.get( storageName ) === '1' );
		const inProgress = ref( 0 );
		const translatableNodes = ref( [] );
		const translatedNodeCount = ref( 0 );
		const errorText = ref( '' );

		// Computed properties

		const translatableNodeCount = computed( () => translatableNodes.value.length );
		const userLanguageName = computed( () => {
			const langNames = mw.language.getData( props.targetLang, 'languageNames' );
			if ( langNames && langNames[ props.targetLang ] !== undefined ) {
				return langNames[ props.targetLang ];
			}
			return props.targetLang;
		} );

		// Functions

		let currentRun = Promise.resolve();
		// Lets an older run notice that the toggle changed and stop.
		let latestRunId = 0;

		/**
		 * Queue a run so that the wikipage.content hook can't start a parallel one.
		 *
		 * @return {Promise}
		 */
		function onToggle() {
			// Catch so that one failed run doesn't block all later runs.
			const runId = ++latestRunId;
			currentRun = currentRun.then( () => applyToggle( runId ) ).catch( mw.log.error );
			return currentRun;
		}

		async function applyToggle( runId ) {
			if ( runId !== latestRunId ) {
				return;
			}
			storage.set( storageName, enabled.value ? '1' : '0' );
			errorText.value = '';
			for ( const node of translatableNodes.value ) {
				if ( runId !== latestRunId ) {
					return;
				}
				if ( !node.isConnected ) {
					// May have been removed since being queried in init.js
					continue;
				}
				if ( !enabled.value ) {
					if ( node.nodeValueTranslated === undefined ) {
						// Never translated, so nothing to restore.
						continue;
					}
					// Disable by returning to untranslated values.
					node.nodeValue = node.nodeValueUntranslated;
					node.parentElement.lang = node.langOriginal;
					if ( node.dirOriginal ) {
						node.parentElement.dir = node.dirOriginal;
					} else {
						node.parentElement.removeAttribute( 'dir' );
					}
					continue;
				}

				if ( node.nodeValueTranslated !== undefined ) {
					// If this node has been translated already, switch to that value.
					node.nodeValue = node.nodeValueTranslated;
					node.parentElement.lang = props.targetLang;
					node.parentElement.dir = props.targetLangDir;
				} else {
					// Otherwise, get the translation.
					node.nodeValueUntranslated = node.nodeValue;
					node.parentElement.style.opacity = '0.6';
					inProgress.value++;
					// Note that node.lang has been set in the init script.
					const translatedHtml = await getTranslation(
						node.nodeValueUntranslated,
						node.lang
					);
					node.parentElement.style.opacity = '';
					inProgress.value--;
					if ( translatedHtml === null ) {
						return;
					}
					node.langOriginal = node.lang;
					node.dirOriginal = node.dir;
					translatedNodeCount.value++;
					node.nodeValueTranslated = translatedHtml;
					if ( runId !== latestRunId ) {
						// Toggled meanwhile: keep the translation for later, but don't show it.
						return;
					}
					node.parentElement.lang = props.targetLang;
					node.parentElement.dir = props.targetLangDir;
					node.nodeValue = node.nodeValueTranslated;
				}
			}
		}

		/**
		 * @param {string} html
		 * @param {string} srcLang
		 * @return {Promise<string|null>} Null on failure, after setting the error.
		 */
		async function getTranslation( html, srcLang ) {
			const url = `https://cxserver.wikimedia.org/v1/mt/${ srcLang }/${ props.targetLang }/MinT`;
			// Old browsers without AbortController (Safari < 12.1) get no timeout.
			const controller = window.AbortController ? new AbortController() : null;
			const timeoutId = controller &&
				setTimeout( () => controller.abort(), requestTimeoutMs );
			let body;
			try {
				const response = await fetch( url, {
					method: 'POST',
					headers: {
						Accept: 'application/json',
						'Content-Type': 'application/json'
					},
					body: JSON.stringify( { html: html } ),
					signal: controller && controller.signal
				} );
				body = await response.text();
			} catch ( e ) {
				errorText.value = mw.msg( e.name === 'AbortError' ?
					'communityrequests-translation-error-timeout' :
					'communityrequests-translation-error-network'
				);
				return null;
			} finally {
				clearTimeout( timeoutId );
			}

			// It is not always JSON that is returned. T373418.
			let responseBody;
			try {
				responseBody = JSON.parse( body );
			} catch ( e ) {
				responseBody = {};
			}
			if ( !responseBody.contents ) {
				mw.log.warn( 'Invalid MinT response: ' + body );
				errorText.value = mw.msg( 'communityrequests-translation-error-invalid-response' );
				return null;
			}

			// Wrap output with spaces if the input was (MinT strips them).
			return ( html.startsWith( ' ' ) ? ' ' : '' ) +
				responseBody.contents +
				( html.endsWith( ' ' ) ? ' ' : '' );
		}

		/**
		 * Process all DOM nodes that need to be translated.
		 *
		 * @todo More needs to be done here to select nodes and/or elements that are
		 * actually needing to be translated and that are of the most appropriate size
		 * and scope. Probably we should be collecting elements and not leaf nodes, but
		 * if we do that then in many cases we end up also having translations inside
		 * them, so more work is needed there.
		 *
		 * @param {Element} content DOM containing at least one .mw-parser-output element.
		 * @param {string} targetLang
		 */
		async function setTranslatableNodes( content, targetLang ) {
			// We need to translate nodes in the header and those in the mw-parser-output area
			const parserOutputs = content.querySelectorAll( '.mw-body-header, .mw-parser-output' );

			if ( parserOutputs === null ) {
				return;
			}

			const nodes = [];
			const pageContentLang = mw.config.get( 'wgPageContentLanguage' );
			const supportedLangs = await getSupportedLangs( targetLang );
			parserOutputs.forEach( ( parserOutput ) => {
				// Find all text nodes that are in a different language to the interface language.
				const walker = document.createTreeWalker(
					parserOutput,
					NodeFilter.SHOW_TEXT,
					( node ) => {
						// Skip empty nodes, and everything in the <languages /> bar.
						if ( node.nodeValue.trim() === '' ||
							node.parentElement.closest( '.mw-pt-languages' )
						) {
							return NodeFilter.FILTER_SKIP;
						}
						// If the ancestor language is not the same as the page content language
						// then the source language should be the ancestor lang;
						// otherwise, use the content language.
						const ancestorLang = node.parentElement.closest( '[lang]' ).lang;
						const sourceLang = ( ancestorLang !== pageContentLang && ancestorLang !== targetLang ) ?
							ancestorLang :
							pageContentLang;

						// Skip if they're the same language.
						if ( sourceLang === targetLang ||
							// Skip style elements.
							node.parentElement instanceof HTMLStyleElement ||
							// Skip noscript, whose content is raw HTML when JS is enabled.
							node.parentElement.tagName === 'NOSCRIPT' ||
							// Skip if any parent has `.translate-no`. T161486.
							// @todo Fix this to permit `.translate-yes`
							// to be inside a `.translate-no`.
							node.parentElement.closest( '.translate-no' )
						) {
							return NodeFilter.FILTER_SKIP;
						}
						// Check if the source lang can be translated to the target lang.
						if ( !supportedLangs.includes( sourceLang ) ) {
							return NodeFilter.FILTER_SKIP;
						}
						// Save the lang on the node
						// for easier access when sending it for translation.
						node.lang = sourceLang;

						// Make it easier to see what would be translated when ?debug=1 is in the URL.
						if ( mw.config.get( 'debug' ) ) {
							node.parentElement.style.background = 'rgba( 0, 0, 255, 0.1 )';
						}

						return NodeFilter.FILTER_ACCEPT;
					}
				);

				// Get all nodes.
				let n = walker.nextNode();

				while ( n ) {
					nodes.push( n );
					n = walker.nextNode();
				}
			} );
			translatableNodes.value = nodes;
		}

		/**
		 * Get all source languages supported by MinT for the given target language,
		 * caching the result in localStorage for a day to avoid re-querying on every
		 * page load.
		 *
		 * @param {string} targetLang The target language code.
		 * @return {Array<string,Array<string>>}
		 */
		async function getSupportedLangs( targetLang ) {
			const localStorageKey = 'ext-CommunityRequests-langlist-' + targetLang;
			const stored = storage.get( localStorageKey );
			if ( stored ) {
				return JSON.parse( stored );
			}
			const url = 'https://cxserver.wikimedia.org/v1/list/mt';
			let mintLangs;
			try {
				const response = await fetch( url );
				mintLangs = ( await response.json() ).MinT;
			} catch ( e ) {
				mintLangs = null;
			}
			if ( !mintLangs ) {
				// Do not cache a failed request, so the next page load tries again.
				return [];
			}
			const sourceLangs = [];
			// The API maps each language to those that it can be translated to,
			// but we want a list of all possible source langs for our target.
			if ( mintLangs[ targetLang ] ) {
				for ( const sourceLang of Object.keys( mintLangs ) ) {
					if ( mintLangs[ sourceLang ].includes( targetLang ) ) {
						sourceLangs.push( sourceLang );
					}
				}
			}
			// Store for 24 hours.
			storage.set( localStorageKey, JSON.stringify( sourceLangs ), 60 * 60 * 24 );
			return sourceLangs;
		}

		// Lifecycle hooks
		onMounted( () => {
			mw.hook( 'wikipage.content' ).add( async () => {
				// We need to translate some nodes in the element with id "content"
				await setTranslatableNodes( mw.util.$content[ 0 ], props.targetLang );

				if ( enabled.value ) {
					await onToggle();
				}
			} );
		} );

		return {
			cdxIconRobot,
			enabled,
			inProgress,
			translatedNodeCount,
			translatableNodeCount,
			errorText,
			userLanguageName,
			onToggle
		};
	}
} );
</script>

<style lang="less">
@import 'mediawiki.skin.variables.less';

.ext-communityrequests-mint {
	margin-top: @spacing-50;
}
</style>
