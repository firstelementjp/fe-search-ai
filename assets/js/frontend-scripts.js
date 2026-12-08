/**
 * FE Search AI Frontend Scripts
 *
 * This file handles all the JavaScript functionality for the public-facing
 * chat UI, including sending messages, streaming responses, handling
 * session history, and managing user interaction events.
 *
 * @package
 * @since      1.0.0
 */

/* global fe_search_ai_ajax_obj, marked */

// Initialize WordPress internationalization functions.
// Fallback to identity translation to prevent the whole frontend UI from breaking
// if wp.i18n is not available due to load order or caching issues.
const __ = window.wp?.i18n?.__ || (text => text);

/**
 * Configuration constants for FE Search AI
 */
const FE_SEARCH_AI_CONFIG = {
	// Animation speed settings (1-10 scale)
	ANIMATION: {
		MIN_SPEED: 1,
		MAX_SPEED: 10,
		DEFAULT_SPEED: 3,
		INTERVALS: {
			1: 160, // Very slow
			2: 110, // Slow
			3: 70, // Normal
		},
		FAST_END_INTERVAL: 25, // Speed 9 equivalent
		IMMEDIATE_INTERVAL: 20, // Speed 10 fallback
		IMMEDIATE_CHARS: 10000, // Speed 10 character count
		MIN_CHARS_FAST: 2, // Minimum chars at speed 4
		MAX_CHARS_FAST: 15, // Maximum chars at speed 9
	},

	// Chat settings
	CHAT: {
		HISTORY_LIMIT: 10, // Number of messages to include in history
		FEEDBACK_RATINGS: {
			GOOD: '1',
			BAD: '-1',
		},
		HTTP_STATUS: {
			RATE_LIMIT: 429,
		},
	},

	// Storage keys
	STORAGE: {
		SESSION_ID: 'fe_search_ai_session_id',
		CHAT_HISTORY: 'fe_search_ai_chat_history',
		SEND_MODE: 'fe_search_ai_send_mode',
		USER_CONSENT: 'fe_search_ai_user_consented',
		SESSION_LOGS: 'fe_search_ai_session_logs',
		ANALYTICS_OPT_OUT: 'fe_search_ai_analytics_opt_out',
		INPUT_HEIGHT: 'fe_search_ai_input_height',
	},

	// UI update intervals
	INTERVALS: {
		QUEUE_CHECK: 50, // ms to check if queue is empty
	},

	// Send mode options
	SEND_MODES: ['enter', 'shift_enter', 'cmd_enter'],

	// Stream parsing
	STREAM: {
		DATA_PREFIX_LENGTH: 6, // Length of "data: " prefix
	},

	// Error handling
	ERRORS: {
		TYPES: {
			NETWORK: 'network_error',
			RATE_LIMIT: 'rate_limit',
			STORAGE: 'storage_error',
			PARSE: 'parse_error',
			LOGGING: 'logging_error',
			UNKNOWN: 'unknown_error',
		},
		MESSAGES: {
			network_error: __(
				'Network error occurred. Please check your connection.',
				'fe-search-ai'
			),
			rate_limit: __('Rate limit exceeded. Please try again later.', 'fe-search-ai'),
			storage_error: __(
				'Storage error occurred. Some features may not work properly.',
				'fe-search-ai'
			),
			parse_error: __('Data parsing error occurred. Please try again.', 'fe-search-ai'),
			unknown_error: __('An error occurred. Please try again.', 'fe-search-ai'),
		},
	},
};

/**
 * A simple wrapper for WordPress AJAX calls using the Fetch API.
 * @param {string} action - The wp_ajax_{action} hook to target.
 * @param {Object} data   - Additional data to send in the request body.
 * @return {Promise<object>} - A promise that resolves to the JSON response.
 */
async function wpPost(action, data = {}) {
	const formData = new URLSearchParams({ action, ...data });
	const response = await fetch(fe_search_ai_ajax_obj.ajax_url, {
		method: 'POST',
		headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
		body: formData,
	});
	return response.json();
}

/**
 * Handles errors in a consistent way across the application.
 *
 * @param {Error|string} error       - The error object or error type string.
 * @param {string}       context     - Context where the error occurred.
 * @param {boolean}      showMessage - Whether to show error message to user.
 */
function handleError(error, context = 'unknown', showMessage = true) {
	let errorType = FE_SEARCH_AI_CONFIG.ERRORS.TYPES.UNKNOWN;
	let errorMessage = FE_SEARCH_AI_CONFIG.ERRORS.MESSAGES.unknown_error;

	// Log error for debugging (only in development or if debug mode is enabled)
	if (typeof fe_search_ai_ajax_obj !== 'undefined' && fe_search_ai_ajax_obj.debug) {
		// eslint-disable-next-line no-console
		console.error(`[FE Search AI] Error in ${context}:`, error);
	}

	// Determine error type and message
	if (typeof error === 'string') {
		errorType = error;
		errorMessage = FE_SEARCH_AI_CONFIG.ERRORS.MESSAGES[error] || errorMessage;
	} else if (error instanceof Error) {
		// Categorize error based on message or type
		if (error.message.includes('fetch') || error.message.includes('network')) {
			errorType = FE_SEARCH_AI_CONFIG.ERRORS.TYPES.NETWORK;
			errorMessage = FE_SEARCH_AI_CONFIG.ERRORS.MESSAGES.network_error;
		} else if (error.message.includes('rate_limit') || error.message.includes('429')) {
			errorType = FE_SEARCH_AI_CONFIG.ERRORS.TYPES.RATE_LIMIT;
			errorMessage = FE_SEARCH_AI_CONFIG.ERRORS.MESSAGES.rate_limit;
		} else if (error.message.includes('storage') || error.message.includes('localStorage')) {
			errorType = FE_SEARCH_AI_CONFIG.ERRORS.TYPES.STORAGE;
			errorMessage = FE_SEARCH_AI_CONFIG.ERRORS.MESSAGES.storage_error;
		} else if (error.message.includes('parse') || error.message.includes('JSON')) {
			errorType = FE_SEARCH_AI_CONFIG.ERRORS.TYPES.PARSE;
			errorMessage = FE_SEARCH_AI_CONFIG.ERRORS.MESSAGES.parse_error;
		}
	}

	// Show error message to user if requested and addMessage function is available
	if (showMessage && typeof window.addMessage === 'function') {
		window.addMessage(`${__('Error', 'fe-search-ai')}: ${errorMessage}`, 'system');
	}

	return { errorType, errorMessage };
}

/**
 * Safely executes a function with error handling.
 *
 * @param {Function} fn       - Function to execute.
 * @param {string}   context  - Context for error logging.
 * @param {*}        fallback - Fallback value if function fails.
 * @return {*} Result of function or fallback value.
 */
function safeExecute(fn, context = 'unknown', fallback = null) {
	try {
		return fn();
	} catch (error) {
		handleError(error, context, false); // Don't show message for internal operations
		return fallback;
	}
}

/**
 * Safely executes an async function with error handling.
 *
 * @param {Function} fn       - Async function to execute.
 * @param {string}   context  - Context for error logging.
 * @param {*}        fallback - Fallback value if function fails.
 * @return {Promise<*>} Result of function or fallback value.
 */
async function safeExecuteAsync(fn, context = 'unknown', fallback = null) {
	try {
		return await fn();
	} catch (error) {
		handleError(error, context, false); // Don't show message for internal operations
		return fallback;
	}
}

/**
 * Retrieves and validates all required DOM elements for the chat interface.
 *
 * @return {Object|null} Object containing DOM elements or null if essential elements are missing.
 */
function getChatDOMElements() {
	// Essential elements - if any are missing, we cannot initialize
	const bubble = document.getElementById('fe_search_ai_chat_bubble');
	const chatWindowElement = document.getElementById('fe_search_ai_chat_window');
	const form = document.getElementById('fe_search_ai_chat_form');
	const input = document.getElementById('fe_search_ai_chat_input');
	const messagesContainer = document.getElementById('fe_search_ai_chat_messages');
	const container = document.getElementById('fe_search_ai_chat_container');

	if (!bubble || !chatWindowElement || !form || !input || !messagesContainer || !container) {
		return null;
	}

	// Additional elements that are only needed if basic elements exist
	const closeBtn = document.getElementById('fe_search_ai_chat_close');
	const fullscreenBtn = document.getElementById('fe_search_ai_chat_fullscreen_toggle');
	const optionsToggle = document.getElementById('fe_search_ai_options_toggle');
	const optionsMenu = document.getElementById('fe_search_ai_options_menu');
	const shiftEnterToggle = document.getElementById('fe_search_ai_send_mode_toggle');
	const inputResizer = document.getElementById('fe_search_ai_input_resizer');
	const contextBar = document.getElementById('fe_search_ai_context_bar');
	const contextChip = document.getElementById('fe_search_ai_context_chip');
	const contextChipRemove = document.getElementById('fe_search_ai_context_chip_remove');
	const stopBtn = document.getElementById('fe_search_ai_stop_button');

	return {
		bubble,
		chatWindowElement,
		form,
		input,
		messagesContainer,
		container,
		closeBtn,
		fullscreenBtn,
		optionsToggle,
		optionsMenu,
		shiftEnterToggle,
		inputResizer,
		contextBar,
		contextChip,
		contextChipRemove,
		stopBtn,
	};
}

/**
 * Initializes session management for the chat.
 *
 * @return {Object} Session management object containing sessionId and sessionHistory.
 */
function initializeSessionManagement() {
	let sessionId = safeExecute(
		() => sessionStorage.getItem(FE_SEARCH_AI_CONFIG.STORAGE.SESSION_ID),
		'initializeSessionManagement.get_session'
	);

	if (typeof sessionId !== 'string' || !/^[a-f0-9]{32}$/.test(sessionId)) {
		const randomValues = new Uint32Array(4);
		window.crypto.getRandomValues(randomValues);
		sessionId = Array.from(randomValues, value => value.toString(16).padStart(8, '0')).join('');
		safeExecute(
			() => sessionStorage.setItem(FE_SEARCH_AI_CONFIG.STORAGE.SESSION_ID, sessionId),
			'initializeSessionManagement.set_session'
		);
	}

	const sessionHistory = safeExecute(
		() => JSON.parse(sessionStorage.getItem(FE_SEARCH_AI_CONFIG.STORAGE.CHAT_HISTORY)) || [],
		'initializeSessionManagement.parse_history',
		[]
	);

	return { sessionId, sessionHistory };
}

/**
 * Sets up UI event listeners for the chat interface.
 *
 * @param {Object}      elements                   - DOM elements object.
 * @param {HTMLElement} elements.bubble            - Chat bubble element.
 * @param {HTMLElement} elements.chatWindowElement - Chat window element.
 * @param {HTMLElement} elements.closeBtn          - Close button element.
 * @param {HTMLElement} elements.fullscreenBtn     - Fullscreen button element.
 * @param {HTMLElement} elements.optionsToggle     - Options toggle element.
 * @param {HTMLElement} elements.optionsMenu       - Options menu element.
 * @param {HTMLElement} elements.messagesContainer - Messages container element.
 * @param {HTMLElement} elements.container         - Main container element.
 * @param {Function}    ensureConsentUI            - Function to ensure consent UI is shown.
 */
function setupUIEventListeners(elements, ensureConsentUI) {
	const {
		bubble,
		chatWindowElement,
		messagesContainer,
		container,
		closeBtn,
		fullscreenBtn,
		optionsToggle,
		optionsMenu,
	} = elements;

	// Toggle chat window
	bubble.addEventListener('click', () => {
		chatWindowElement.classList.remove('hidden');
		bubble.classList.add('hidden');
		// Ensure the latest messages are visible when opening the window.
		messagesContainer.scrollTop = messagesContainer.scrollHeight;
		ensureConsentUI();
	});

	// Close button event listener (if close button exists)
	if (closeBtn) {
		closeBtn.addEventListener('click', () => {
			chatWindowElement.classList.add('hidden');
			bubble.classList.remove('hidden');
		});
	}

	// Fullscreen button event listener (if fullscreen button exists)
	if (fullscreenBtn) {
		fullscreenBtn.addEventListener('click', () => {
			container.classList.toggle('is-fullscreen');
		});
	}

	// Options toggle event listener (if options elements exist)
	if (optionsToggle && optionsMenu) {
		optionsToggle.addEventListener('click', () => {
			optionsMenu.classList.toggle('hidden');
		});

		const optionsMenuClose = document.getElementById('fe_search_ai_options_menu_close');
		if (optionsMenuClose) {
			optionsMenuClose.addEventListener('click', () => {
				optionsMenu.classList.add('hidden');
			});
		}
	}
}

/**
 * Sets up keyboard event listener for chat input.
 *
 * @param {HTMLElement} input       - Chat input element.
 * @param {HTMLElement} form        - Chat form element.
 * @param {Function}    getSendMode - Function to get current send mode.
 */
function setupKeyboardEventListener(input, form, getSendMode) {
	/**
	 * Handles keyboard input ("Gatekeeper").
	 * Decides whether to submit the form or create a new line.
	 */
	input.addEventListener('keydown', event => {
		if (event.isComposing || event.key !== 'Enter') {
			return;
		}

		// Prevent default Enter action (form submission or newline).
		event.preventDefault();

		// Get current send mode dynamically
		const sendMode = getSendMode();

		// --- Cmd/Ctrl+Enter mode ---
		if (sendMode === 'cmd_enter') {
			const modifierPressed = event.metaKey || event.ctrlKey;
			if (modifierPressed) {
				// Programmatically trigger the 'submit' event.
				form.dispatchEvent(new Event('submit', { cancelable: true }));
			} else {
				// Cmd/Ctrl+Enter required but only Enter pressed -> newline.
				input.value += '\n';
			}
			return;
		}

		// --- Shift+Enter and Enter modes ---
		const shiftPressed = event.shiftKey;
		const modifierPressed = event.metaKey || event.ctrlKey;
		const shouldSubmit =
			// Shift+Enter mode: submit only on Shift+Enter (no Cmd/Ctrl).
			(sendMode === 'shift_enter' && shiftPressed && !modifierPressed) ||
			// Enter mode: submit only on bare Enter (no Shift, no Cmd/Ctrl).
			(sendMode === 'enter' && !shiftPressed && !modifierPressed);

		if (shouldSubmit) {
			// Programmatically trigger the 'submit' event.
			form.dispatchEvent(new Event('submit', { cancelable: true }));
		} else if (sendMode === 'shift_enter' && !shiftPressed) {
			// Shift+Enter required but only Enter pressed -> newline.
			input.value += '\n';
		}
	});
}

/**
 * Sets up the drag handle that resizes the chat input area.
 *
 * Visitors can change the input height by dragging the handle above the
 * input form, or by using the arrow keys for accessibility. The chosen
 * height is persisted in localStorage.
 *
 * @param {HTMLElement} resizer           - The drag handle element.
 * @param {HTMLElement} input             - Chat input textarea element.
 * @param {HTMLElement} chatWindowElement - Chat window element.
 */
function setupInputResizer(resizer, input, chatWindowElement) {
	const MIN_HEIGHT = 32;
	const KEY_STEP = 8;

	const getMaxHeight = () =>
		Math.max(MIN_HEIGHT, Math.round(chatWindowElement.getBoundingClientRect().height * 0.5));

	const applyHeight = height => {
		const clamped = Math.min(Math.max(height, MIN_HEIGHT), getMaxHeight());
		input.style.height = `${clamped}px`;
		resizer.setAttribute('aria-valuenow', String(clamped));
		return clamped;
	};

	const saveHeight = () => {
		safeExecute(
			() =>
				localStorage.setItem(FE_SEARCH_AI_CONFIG.STORAGE.INPUT_HEIGHT, input.style.height),
			'setupInputResizer.save_height'
		);
	};

	// Restore a previously saved height.
	const savedHeight = parseInt(
		safeExecute(
			() => localStorage.getItem(FE_SEARCH_AI_CONFIG.STORAGE.INPUT_HEIGHT),
			'setupInputResizer.restore_height',
			null
		),
		10
	);
	if (Number.isFinite(savedHeight)) {
		applyHeight(savedHeight);
	}

	resizer.addEventListener('pointerdown', event => {
		event.preventDefault();
		resizer.setPointerCapture(event.pointerId);
		const startY = event.clientY;
		const startHeight = input.getBoundingClientRect().height;

		const onMove = moveEvent => {
			// Dragging upward increases the input height.
			applyHeight(startHeight + (startY - moveEvent.clientY));
		};
		const onEnd = () => {
			resizer.removeEventListener('pointermove', onMove);
			resizer.removeEventListener('pointerup', onEnd);
			resizer.removeEventListener('pointercancel', onEnd);
			saveHeight();
		};

		resizer.addEventListener('pointermove', onMove);
		resizer.addEventListener('pointerup', onEnd);
		resizer.addEventListener('pointercancel', onEnd);
	});

	// Keyboard support for accessibility.
	resizer.addEventListener('keydown', event => {
		if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') {
			return;
		}
		event.preventDefault();
		const delta = event.key === 'ArrowUp' ? KEY_STEP : -KEY_STEP;
		applyHeight(input.getBoundingClientRect().height + delta);
		saveHeight();
	});
}

/**
 * Sets up send mode event listener.
 *
 * @param {HTMLElement} shiftEnterToggle - Send mode toggle element.
 * @param {Function}    setSendMode      - Function to update send mode.
 */
function setupSendModeEventListener(shiftEnterToggle, setSendMode) {
	shiftEnterToggle.addEventListener('change', () => {
		let nextMode = shiftEnterToggle.value;
		if (!FE_SEARCH_AI_CONFIG.SEND_MODES.includes(nextMode)) {
			nextMode = 'enter';
		}
		setSendMode(nextMode);
		localStorage.setItem(FE_SEARCH_AI_CONFIG.STORAGE.SEND_MODE, nextMode);
	});
}

/**
 * Initializes send mode settings.
 *
 * @param {HTMLElement} shiftEnterToggle - The send mode toggle element.
 * @return {string} The configured send mode.
 */
function initializeSendModeSettings(shiftEnterToggle) {
	const storedSendMode = localStorage.getItem(FE_SEARCH_AI_CONFIG.STORAGE.SEND_MODE);
	let sendMode = storedSendMode || fe_search_ai_ajax_obj.send_mode || 'enter';

	if (!FE_SEARCH_AI_CONFIG.SEND_MODES.includes(sendMode)) {
		sendMode = 'enter';
	}

	// Reflect initial state in the dropdown
	if (shiftEnterToggle) {
		shiftEnterToggle.value = sendMode;
	}

	return sendMode;
}

/**
 * Initializes the FE Search AI chat interface.
 *
 * This function sets up the entire chat UI including:
 * - DOM element caching and validation
 * - Session management (ID generation and history)
 * - Event listeners for user interactions
 * - Privacy consent handling
 * - Form submission and streaming response handling
 *
 * @return {void}
 */
function initFEAIChat() {
	// DOM Element Caching
	const domElements = getChatDOMElements();
	if (!domElements) {
		return; // Essential DOM elements are missing
	}

	const {
		bubble,
		chatWindowElement,
		form,
		input,
		messagesContainer,
		container,
		shiftEnterToggle,
		inputResizer,
		contextBar,
		contextChip,
		contextChipRemove,
		stopBtn,
	} = domElements;

	// Prevent duplicate initialization
	if (container.dataset.initialized) {
		return; // Already initialized.
	}
	container.dataset.initialized = 'true';

	// Handle fullscreen mode on load
	if (container.classList.contains('is-fullscreen')) {
		chatWindowElement.classList.remove('hidden');
		bubble.classList.add('hidden');
	}

	// Session Management
	const { sessionId, sessionHistory } = initializeSessionManagement();

	// Page context: the chip shown on singular posts/pages carries the post ID
	// that is sent as context_post_id until the visitor removes the chip.
	let contextPostId = contextChip ? parseInt(contextChip.dataset.postId, 10) || 0 : 0;
	contextChipRemove?.addEventListener('click', () => {
		contextPostId = 0;
		contextBar?.remove();
	});

	// State Variables
	let characterQueue = [];
	let renderInterval;
	let currentAiMessageElement = null;
	let fullResponse = '';
	// Controller for the in-flight stream request; aborting it stops generation.
	let activeAbortController = null;
	// Typing animation configuration, derived from PHP setting animation_speed (1-10).
	let typingCharsPerTick = 3;
	let typingInterval = 50;
	let typingImmediate = false; // If true, attempt immediate rendering when chunks arrive.
	const privacyConfig = fe_search_ai_ajax_obj.privacy || {};
	const consentStorageKey = FE_SEARCH_AI_CONFIG.STORAGE.USER_CONSENT;

	/**
	 * Returns the current versioned consent state.
	 *
	 * @return {Object|null} Consent state or null.
	 */
	function getConsentState() {
		return safeExecute(
			() => {
				const raw = localStorage.getItem(consentStorageKey);
				if (!raw || raw === '1' || raw === 'true') {
					if (raw) localStorage.removeItem(consentStorageKey);
					return null;
				}
				const state = JSON.parse(raw);
				if (!state || state.version !== privacyConfig.version || !state.token) {
					localStorage.removeItem(consentStorageKey);
					return null;
				}
				return state;
			},
			'getConsentState',
			null
		);
	}

	/**
	 * Checks whether current required consent exists.
	 *
	 * @return {boolean} Whether chat may proceed.
	 */
	function hasUserConsented() {
		if (!privacyConfig.enable_consent) return true;
		const state = getConsentState();
		return Boolean(state && state.purposes && state.purposes.terms);
	}

	/**
	 * Returns the current consent bearer token.
	 *
	 * @return {string} Consent token.
	 */
	function getConsentToken() {
		return getConsentState()?.token || '';
	}

	/**
	 * Returns the configured conversation analytics permission mode.
	 *
	 * @return {string} Analytics mode.
	 */
	function getAnalyticsMode() {
		if (privacyConfig.analytics_mode) {
			return privacyConfig.analytics_mode;
		}
		return privacyConfig.analytics_available ? 'opt_in' : 'off';
	}

	/**
	 * Checks whether conversation content may be sent for analytics storage.
	 *
	 * @return {boolean} Whether analytics storage is currently enabled.
	 */
	function isAnalyticsEnabled() {
		const mode = getAnalyticsMode();
		if (!privacyConfig.analytics_available || mode === 'off') return false;
		if (mode === 'notice') return true;

		const consentState = getConsentState();
		if (mode === 'opt_in') {
			return Boolean(consentState?.purposes?.conversation_analytics);
		}
		if (mode === 'opt_out') {
			if (consentState?.purposes && 'conversation_analytics' in consentState.purposes) {
				return Boolean(consentState.purposes.conversation_analytics);
			}
			return localStorage.getItem(FE_SEARCH_AI_CONFIG.STORAGE.ANALYTICS_OPT_OUT) !== '1';
		}
		return false;
	}

	/**
	 * Stores versioned consent returned by the server.
	 *
	 * @param {Object} consent Consent response.
	 * @return {void}
	 */
	function setConsentState(consent) {
		const state = {
			token: consent.token,
			version: consent.version,
			purposes: consent.purposes,
			accepted_at: consent.accepted_at,
		};
		safeExecute(
			() => localStorage.setItem(consentStorageKey, JSON.stringify(state)),
			'setConsentState'
		);
	}

	/**
	 * Updates the visible logging status from the active consent state.
	 *
	 * @return {void}
	 */
	function updatePrivacyStatus() {
		const notice = document.getElementById('fe_search_ai_privacy_notice');
		const consentState = getConsentState();
		const analyticsMode = getAnalyticsMode();
		const analyticsEnabled = isAnalyticsEnabled();
		const preferences = document.getElementById('fe_search_ai_analytics_preferences');
		const preferenceToggle = document.getElementById(
			'fe_search_ai_analytics_preference_toggle'
		);
		const preferenceStatus = document.getElementById(
			'fe_search_ai_analytics_preference_status'
		);

		if (preferences) {
			const usesServerConsent =
				privacyConfig.enable_consent && ['opt_in', 'opt_out'].includes(analyticsMode);
			preferences.hidden = analyticsMode === 'notice' || (usesServerConsent && !consentState);
		}
		if (preferenceToggle) {
			preferenceToggle.checked = analyticsEnabled;
		}
		if (preferenceStatus) {
			preferenceStatus.textContent = analyticsEnabled
				? __('Analytics is on for this browser.', 'fe-search-ai')
				: __('Analytics is off for this browser.', 'fe-search-ai');
		}

		if (!notice) return;
		notice.querySelector('.fe-search-ai-analytics-status')?.remove();
		if (privacyConfig.analytics_available) {
			const status = document.createElement('p');
			status.className = 'fe-search-ai-logging-status fe-search-ai-analytics-status';
			if (analyticsEnabled) {
				status.textContent =
					analyticsMode === 'opt_in'
						? fe_search_ai_ajax_obj.analytics_status_message ||
							'Conversation content from this browser is currently being recorded for conversation analytics (personal information is masked).'
						: __(
								'Conversation content is currently being recorded for analytics under the site privacy notice (personal information is masked).',
								'fe-search-ai'
							);
			} else {
				status.textContent = __(
					'Conversation content from this browser is not currently being recorded for analytics.',
					'fe-search-ai'
				);
			}
			notice.appendChild(status);
		}
	}

	/**
	 * Requests and stores a new consent token.
	 *
	 * @param {boolean} analytics Whether optional analytics was selected.
	 * @return {Promise<boolean>} Whether consent was saved.
	 */
	async function recordConsent(analytics) {
		const response = await wpPost('fe_search_ai_record_consent', {
			nonce: fe_search_ai_ajax_obj.nonce,
			version: privacyConfig.version,
			terms: '1',
			conversation_analytics: analytics ? '1' : '0',
		});
		if (!response.success || !response.data?.token) return false;
		setConsentState(response.data);
		updatePrivacyStatus();
		document.getElementById('fe_search_ai_consent_menu_item')?.removeAttribute('hidden');
		document.getElementById('fe_search_ai_analytics_preferences')?.removeAttribute('hidden');
		return true;
	}

	/**
	 * Ensure consent UI is shown.
	 *
	 * @return {void}
	 */
	function ensureConsentUI() {
		if (!privacyConfig.enable_consent || hasUserConsented()) return;
		disableForm();
		if (container.querySelector('.fe-search-ai-consent')) return;

		const consentWrapper = document.createElement('div');
		consentWrapper.className = 'fe-search-ai-consent';
		const consentMessage = document.createElement('div');
		consentMessage.className = 'fe-search-ai-consent-message';
		setSanitizedHtmlContent(consentMessage, privacyConfig.consent_message || '');
		const termsLabel = document.createElement('label');
		termsLabel.className = 'fe-search-ai-consent-check';
		const termsCheckbox = document.createElement('input');
		termsCheckbox.type = 'checkbox';
		termsCheckbox.className = 'fe-search-ai-consent-checkbox';
		const termsText = document.createElement('span');
		termsText.textContent =
			privacyConfig.terms_label || __('I agree to the Terms of Service.', 'fe-search-ai');
		termsLabel.append(termsCheckbox, termsText);
		consentWrapper.append(consentMessage, termsLabel);

		let analyticsCheckbox = null;
		if (['opt_in', 'opt_out'].includes(getAnalyticsMode())) {
			const analyticsLabel = document.createElement('label');
			analyticsLabel.className = 'fe-search-ai-consent-check fe-search-ai-consent-optional';
			analyticsCheckbox = document.createElement('input');
			analyticsCheckbox.type = 'checkbox';
			analyticsCheckbox.className = 'fe-search-ai-consent-checkbox';
			analyticsCheckbox.checked =
				getAnalyticsMode() === 'opt_out' &&
				localStorage.getItem(FE_SEARCH_AI_CONFIG.STORAGE.ANALYTICS_OPT_OUT) !== '1';
			const analyticsText = document.createElement('span');
			analyticsText.textContent = privacyConfig.analytics_label;
			analyticsLabel.append(analyticsCheckbox, analyticsText);
			consentWrapper.appendChild(analyticsLabel);
		}

		const acceptBtn = document.createElement('button');
		acceptBtn.type = 'button';
		acceptBtn.className = 'fe-search-ai-consent-accept';
		acceptBtn.textContent = __('Start chat', 'fe-search-ai');
		consentWrapper.appendChild(acceptBtn);
		chatWindowElement.appendChild(consentWrapper);

		termsCheckbox.addEventListener('change', () => {
			acceptBtn.classList.toggle('is-active', termsCheckbox.checked);
		});
		acceptBtn.addEventListener('click', async () => {
			if (!termsCheckbox.checked) {
				termsCheckbox.focus();
				return;
			}
			acceptBtn.disabled = true;
			const saved = await recordConsent(Boolean(analyticsCheckbox?.checked));
			if (!saved) {
				acceptBtn.disabled = false;
				return;
			}
			consentWrapper.remove();
			enableForm();
		});
	}

	updatePrivacyStatus();

	// Initialize Settings
	const sendMode = initializeSendModeSettings(shiftEnterToggle);

	// Event Listeners

	// Setup UI event listeners
	setupUIEventListeners(domElements, ensureConsentUI);

	// Setup send mode event listener with a setter function
	let currentSendMode = sendMode;
	const setSendMode = newMode => {
		currentSendMode = newMode;
	};
	setupSendModeEventListener(shiftEnterToggle, setSendMode);

	// Setup keyboard event listener with dynamic send mode
	setupKeyboardEventListener(input, form, () => currentSendMode);

	// Setup input resize handle (drag or arrow keys to adjust input height).
	if (inputResizer) {
		setupInputResizer(inputResizer, input, chatWindowElement);
	}

	const clearHistoryButton = document.getElementById('fe_search_ai_clear_history');
	const consentMenuItem = document.getElementById('fe_search_ai_consent_menu_item');
	const withdrawConsentButton = document.getElementById('fe_search_ai_withdraw_consent');
	if (consentMenuItem && !getConsentState()) consentMenuItem.hidden = true;
	clearHistoryButton?.addEventListener('click', () => {
		sessionStorage.removeItem(FE_SEARCH_AI_CONFIG.STORAGE.CHAT_HISTORY);
		sessionStorage.removeItem(FE_SEARCH_AI_CONFIG.STORAGE.SESSION_LOGS);
		sessionStorage.removeItem(FE_SEARCH_AI_CONFIG.STORAGE.SESSION_ID);
		window.location.reload();
	});
	withdrawConsentButton?.addEventListener('click', async () => {
		const confirmationMessage =
			privacyConfig.withdrawal_data_handling === 'anonymize_linked_text'
				? __(
						'Withdrawing consent stops future storage and removes stored question and answer text linked to this browser. Continue?',
						'fe-search-ai'
					)
				: __('Withdraw privacy consent?', 'fe-search-ai');
		// eslint-disable-next-line no-alert -- Withdrawal requires explicit confirmation.
		if (!window.confirm(confirmationMessage)) return;

		withdrawConsentButton.disabled = true;
		const token = getConsentToken();
		if (token) {
			let revocationRequestSucceeded = false;
			try {
				const response = await wpPost('fe_search_ai_revoke_consent', {
					nonce: fe_search_ai_ajax_obj.nonce,
					consent_token: token,
				});
				revocationRequestSucceeded =
					!!response?.success && response?.data?.revoked === true;
			} catch {
				revocationRequestSucceeded = false;
			}
			if (!revocationRequestSucceeded) {
				// eslint-disable-next-line no-alert -- Withdrawal failure must be visible before local cleanup.
				window.alert(__('An error occurred. Please try again.', 'fe-search-ai'));
				withdrawConsentButton.disabled = false;
				return;
			}
		}
		if (getAnalyticsMode() === 'opt_out') {
			localStorage.setItem(FE_SEARCH_AI_CONFIG.STORAGE.ANALYTICS_OPT_OUT, '1');
		}
		localStorage.removeItem(consentStorageKey);
		sessionStorage.removeItem(FE_SEARCH_AI_CONFIG.STORAGE.CHAT_HISTORY);
		sessionStorage.removeItem(FE_SEARCH_AI_CONFIG.STORAGE.SESSION_LOGS);
		sessionStorage.removeItem(FE_SEARCH_AI_CONFIG.STORAGE.SESSION_ID);
		window.location.reload();
	});

	const analyticsPreferenceToggle = document.getElementById(
		'fe_search_ai_analytics_preference_toggle'
	);
	const updateAnalyticsConsentButton = document.getElementById(
		'fe_search_ai_update_analytics_consent'
	);
	const analyticsPreferenceMessage = document.getElementById(
		'fe_search_ai_analytics_preference_message'
	);
	updateAnalyticsConsentButton?.addEventListener('click', async () => {
		if (!analyticsPreferenceToggle) return;
		const token = getConsentToken();
		if (!token) {
			if (getAnalyticsMode() === 'opt_out' && !privacyConfig.enable_consent) {
				if (analyticsPreferenceToggle.checked) {
					localStorage.removeItem(FE_SEARCH_AI_CONFIG.STORAGE.ANALYTICS_OPT_OUT);
				} else {
					localStorage.setItem(FE_SEARCH_AI_CONFIG.STORAGE.ANALYTICS_OPT_OUT, '1');
				}
				updatePrivacyStatus();
				if (analyticsPreferenceMessage) {
					analyticsPreferenceMessage.textContent = __(
						'Preference saved.',
						'fe-search-ai'
					);
				}
			}
			return;
		}
		updateAnalyticsConsentButton.disabled = true;
		if (analyticsPreferenceMessage) analyticsPreferenceMessage.textContent = '';
		try {
			const response = await wpPost('fe_search_ai_update_consent', {
				nonce: fe_search_ai_ajax_obj.nonce,
				consent_token: token,
				conversation_analytics: analyticsPreferenceToggle.checked ? '1' : '0',
			});
			if (!response.success || !response.data?.token) {
				throw new Error('consent_update_failed');
			}
			setConsentState(response.data);
			updatePrivacyStatus();
			if (analyticsPreferenceMessage) {
				analyticsPreferenceMessage.textContent = __('Preference saved.', 'fe-search-ai');
			}
		} catch (error) {
			handleError(error, 'update_analytics_consent', false);
			if (analyticsPreferenceMessage) {
				analyticsPreferenceMessage.textContent = __(
					'Could not save the preference. Please try again.',
					'fe-search-ai'
				);
			}
		} finally {
			updateAnalyticsConsentButton.disabled = false;
		}
	});

	// Abort the in-flight request when the visitor presses the stop button.
	stopBtn?.addEventListener('click', () => {
		activeAbortController?.abort();
	});

	/**
	 * Handles the actual form submission ("Worker").
	 * This is triggered by the 'keydown' listener or the send button.
	 */
	form.addEventListener('submit', function (e) {
		e.preventDefault();

		// If privacy consent is required but not yet given, block submission.
		if (privacyConfig.enable_consent && !hasUserConsented()) {
			ensureConsentUI();
			return;
		}

		// Check session message limit
		const SESSION_LIMIT = fe_search_ai_ajax_obj.ip_limit_count;
		if (SESSION_LIMIT > 0 && sessionHistory.length > SESSION_LIMIT * 2) {
			addMessage(
				__(
					'You have reached the message limit for this session. Please refresh the page to start a new conversation.',
					'fe-search-ai'
				),
				'system'
			);
			return;
		}

		const question = input.value.trim();
		if (!question) return;

		// Update the session history variable
		addMessage(question, 'user');
		sessionHistory.push({ role: 'user', content: question });

		const recentHistory = sessionHistory.slice(-FE_SEARCH_AI_CONFIG.CHAT.HISTORY_LIMIT);
		input.value = '';
		input.style.height = 'auto'; // Reset height
		disableForm();
		showStopControl();

		// Aborting this controller cancels the fetch, which also propagates
		// upstream: the PHP stream detects the disconnect and stops the
		// provider request, preventing further token generation.
		activeAbortController = new AbortController();
		const requestSignal = activeAbortController.signal;

		/**
		 * Finalizes the UI after the visitor aborts the response.
		 * Renders any partially received text, drops the unanswered exchange
		 * from the session history, and restores the input form.
		 */
		function finalizeAbortedRequest() {
			// Ignore stale callbacks once a newer request has taken over.
			if (activeAbortController && activeAbortController.signal !== requestSignal) {
				return;
			}
			clearInterval(renderInterval);
			// Flush chunks that arrived but were still queued for rendering.
			if (characterQueue.length > 0) {
				fullResponse += characterQueue.join('');
				characterQueue = [];
			}
			if ('' === fullResponse.trim()) {
				aiMessageWrapperForFeedback.remove();
				addMessage(__('Response stopped.', 'fe-search-ai'), 'system');
			} else {
				setMarkdownContent(aiMessageWrapperForFeedback, fullResponse);
				const stoppedNote = document.createElement('div');
				stoppedNote.className = 'fe-search-ai-stopped-note';
				stoppedNote.textContent = __('Response stopped.', 'fe-search-ai');
				aiMessageWrapperForFeedback.appendChild(stoppedNote);
			}
			// The aborted exchange is not part of the conversation: remove the
			// question from history and skip logging and feedback entirely.
			if (
				sessionHistory.length > 0 &&
				sessionHistory[sessionHistory.length - 1].role === 'user'
			) {
				sessionHistory.pop();
				safeExecute(
					() =>
						sessionStorage.setItem(
							FE_SEARCH_AI_CONFIG.STORAGE.CHAT_HISTORY,
							JSON.stringify(sessionHistory)
						),
					'finalizeAbortedRequest.persist_history'
				);
			}
			enableForm();
		}

		const aiMessageWrapperForFeedback = addMessage('', 'ai');
		currentAiMessageElement = aiMessageWrapperForFeedback.querySelector('p');
		const spinner = document.createElement('span');
		spinner.className = 'fe-search-ai-spinner';
		currentAiMessageElement.appendChild(spinner);

		fullResponse = '';
		let contextFound = false;
		let sequenceId = '';
		let isFirstChunk = true;
		let currentLogId = null;
		let currentMetricId = null;
		let references = null;

		startRenderingQueue();

		// Send the page language so REST requests resolve the correct locale;
		// multilingual plugins cannot detect it on unauthenticated requests.
		const streamUrl = new URL(fe_search_ai_ajax_obj.rest_url);
		if (fe_search_ai_ajax_obj.rest_lang) {
			streamUrl.searchParams.set('lang', fe_search_ai_ajax_obj.rest_lang);
		}

		fetch(streamUrl.toString(), {
			method: 'POST',
			signal: requestSignal,
			headers: {
				'X-WP-Nonce': fe_search_ai_ajax_obj.rest_nonce,
				'X-FE-AI-Session': sessionId,
				'X-FE-AI-Consent': getConsentToken(),
			},
			body: new URLSearchParams({
				question,
				history: JSON.stringify(recentHistory),
				...(contextPostId > 0 ? { context_post_id: String(contextPostId) } : {}),
			}),
		})
			.then(response => {
				if (!response.ok) {
					clearInterval(renderInterval);
					if (response.status === 403 && privacyConfig.enable_consent) {
						localStorage.removeItem(consentStorageKey);
						hideStopControl();
						ensureConsentUI();
						return;
					}
					if (response.status === FE_SEARCH_AI_CONFIG.CHAT.HTTP_STATUS.RATE_LIMIT) {
						handleError(new Error('rate_limit'));
					} else {
						handleError(new Error('network_error'));
					}
					enableForm();
					return;
				}
				if (!response.body || typeof response.body.getReader !== 'function') {
					response
						.text()
						.then(text => {
							text.split('\n\n').forEach(line => {
								if (line.startsWith('data: ')) {
									const dataContent = line
										.substring(FE_SEARCH_AI_CONFIG.STREAM.DATA_PREFIX_LENGTH)
										.trim();
									if (dataContent === '[DONE]') return;
									try {
										const jsonData = JSON.parse(dataContent);
										if (jsonData.meta) {
											contextFound = jsonData.meta.context_found;
											if (jsonData.meta.sequence_id) {
												sequenceId = jsonData.meta.sequence_id;
											}
										}
										if (jsonData.text) {
											if (isFirstChunk) {
												characterQueue = [];
												isFirstChunk = false;
											}
											characterQueue.push(jsonData.text);
										}
										if (jsonData.references) {
											references = jsonData.references;
										}
									} catch (parseError) {
										handleError(parseError, 'stream_fallback_parse', false);
									}
								}
							});
							waitForQueueToEmpty().then(() => {
								if (requestSignal.aborted) {
									finalizeAbortedRequest();
									return;
								}
								clearInterval(renderInterval);
								setMarkdownContent(aiMessageWrapperForFeedback, fullResponse);
								appendReferences(aiMessageWrapperForFeedback, references);
								sessionHistory.push({
									role: 'assistant',
									content: fullResponse,
									references: Array.isArray(references) ? references : [],
								});
								references = null;
								sessionStorage.setItem(
									FE_SEARCH_AI_CONFIG.STORAGE.CHAT_HISTORY,
									JSON.stringify(sessionHistory)
								);
								enableForm();
							});
						})
						.catch(error => {
							if (requestSignal.aborted || error?.name === 'AbortError') {
								finalizeAbortedRequest();
								return;
							}
							clearInterval(renderInterval);
							handleError(error, 'stream_fallback');
							enableForm();
						});
					return;
				}
				const reader = response.body.getReader();
				const decoder = new TextDecoder('utf-8', { fatal: false });
				let buffer = '';

				function processStream() {
					reader
						.read()
						.then(({ done, value }) => {
							if (done) {
								waitForQueueToEmpty().then(() => {
									if (requestSignal.aborted) {
										finalizeAbortedRequest();
										return;
									}
									clearInterval(renderInterval);
									// Replace the spinner wrapper with the final, parsed content
									setMarkdownContent(aiMessageWrapperForFeedback, fullResponse);
									appendReferences(aiMessageWrapperForFeedback, references);

									sessionHistory.push({
										role: 'assistant',
										content: fullResponse,
										references: Array.isArray(references) ? references : [],
									});
									references = null;
									sessionStorage.setItem(
										FE_SEARCH_AI_CONFIG.STORAGE.CHAT_HISTORY,
										JSON.stringify(sessionHistory)
									);

									// Log conversation and get the log ID back
									logConversation(
										question,
										fullResponse,
										contextFound,
										sequenceId
									)
										.then(logRefs => {
											currentLogId = logRefs?.logId || null;
											currentMetricId = logRefs?.metricId || null;
											if (currentLogId || currentMetricId) {
												const feedbackWrapper =
													document.createElement('div');
												feedbackWrapper.className = 'fe-search-ai-feedback';
												feedbackWrapper.innerHTML = `
											<button class="feedback-btn good" title="Good">
												<svg class="feedback-svg" xmlns="http://www.w3.org/2000/svg" height="20px" viewBox="0 0 24 24" width="20px" fill="currentColor"><path d="M0 0h24v24H0V0zm0 0h24v24H0V0z" fill="none"/><path d="M1 21h4V9H1v12zm22-11c0-1.1-.9-2-2-2h-6.31l.95-4.57.03-.32c0-.41-.17-.79-.44-1.06L14.17 1 7.59 7.59C7.22 7.95 7 8.45 7 9v10c0 1.1.9 2 2 2h9c.83 0 1.54-.5 1.84-1.22l3.02-7.05c.09-.23.14-.47.14-.73v-2z"/></svg>
											</button>
											<button class="feedback-btn bad" title="Bad">
												<svg class="feedback-svg" xmlns="http://www.w3.org/2000/svg" height="20px" viewBox="0 0 24 24" width="20px" fill="currentColor"><path d="M0 0h24v24H0V0zm0 0h24v24H0V0z" fill="none"/><path d="M15 3H6c-.83 0-1.54.5-1.84 1.22l-3.02 7.05c-.09.23-.14.47-.14.73v2c0 1.1.9 2 2 2h6.31l.95 4.57-.03.32c0 .41.17.79.44 1.06L9.83 23l6.59-6.59c.36-.36.58-.86.58-1.41V5c0-1.1-.9-2-2-2zm4 0v12h4V3h-4z"/></svg>
											</button>
										`;
												const goodButton =
													feedbackWrapper.querySelector('.good');
												const badButton =
													feedbackWrapper.querySelector('.bad');
												if (currentLogId) {
													goodButton.dataset.logId = String(currentLogId);
													badButton.dataset.logId = String(currentLogId);
												}
												if (currentMetricId) {
													goodButton.dataset.metricId =
														String(currentMetricId);
													badButton.dataset.metricId =
														String(currentMetricId);
												}
												goodButton.dataset.rating =
													FE_SEARCH_AI_CONFIG.CHAT.FEEDBACK_RATINGS.GOOD;
												badButton.dataset.rating =
													FE_SEARCH_AI_CONFIG.CHAT.FEEDBACK_RATINGS.BAD;
												aiMessageWrapperForFeedback.appendChild(
													feedbackWrapper
												);
											}
										})
										.catch(() => {
											// Swallow logging errors to avoid impacting the chat UI.
										});

									enableForm();
								});
								return;
							}

							const chunk = decoder.decode(value, { stream: true });
							buffer += chunk;
							// Process complete lines only, keep incomplete data in buffer
							const lines = buffer.split('\n\n');
							buffer = lines.pop() || ''; // Keep last incomplete line

							lines.forEach(line => {
								if (line.startsWith('data: ')) {
									const dataContent = line
										.substring(FE_SEARCH_AI_CONFIG.STREAM.DATA_PREFIX_LENGTH)
										.trim();
									if (dataContent === '[DONE]') return;
									try {
										const jsonData = JSON.parse(dataContent);
										if (jsonData.meta) {
											contextFound = jsonData.meta.context_found;
											if (jsonData.meta.sequence_id) {
												sequenceId = jsonData.meta.sequence_id;
											}
										}
										if (jsonData.text) {
											if (isFirstChunk) {
												characterQueue = [];
												isFirstChunk = false;
											}
											// Add text as string to preserve UTF-8 characters
											characterQueue.push(jsonData.text);
										}
										if (jsonData.references) {
											references = jsonData.references;
										}
									} catch (parseError) {
										// Silently ignore malformed JSON chunks in the stream.
									}
								}
							});
							processStream();
						})
						.catch(error => {
							if (requestSignal.aborted || error?.name === 'AbortError') {
								finalizeAbortedRequest();
								return;
							}
							// Handle stream errors gracefully.
							handleStreamError(error);
						});
				}
				processStream();
			})
			.catch(error => {
				if (requestSignal.aborted || error?.name === 'AbortError') {
					finalizeAbortedRequest();
					return;
				}
				// Handle fetch errors gracefully.
				handleError(error, 'fetch_request');
				enableForm();
			});
	});

	/**
	 * Handles clicks on the feedback (good/bad) buttons using event delegation.
	 */
	messagesContainer.addEventListener('click', function (event) {
		const button = event.target.closest('.feedback-btn');
		if (button) {
			const logId = button.dataset.logId || '0';
			const metricId = button.dataset.metricId || '0';
			const rating = button.dataset.rating;
			const feedbackWrapper = button.parentElement;

			if ((logId === '0' && metricId === '0') || !rating) return;

			wpPost('fe_search_ai_rate_answer', {
				nonce: fe_search_ai_ajax_obj.nonce,
				log_id: logId,
				metric_id: metricId,
				session_id: sessionId,
				consent_token: getConsentToken(),
				rating,
			});

			feedbackWrapper.querySelectorAll('.feedback-btn').forEach(btn => {
				btn.disabled = true;
				if (btn !== button) {
					btn.style.opacity = '0.5';
				}
			});
			const thanksMessage = document.createElement('span');
			thanksMessage.className = 'fe-search-ai-feedback-thanks';
			thanksMessage.textContent = __('Thank you for your feedback!', 'fe-search-ai');
			feedbackWrapper.replaceWith(thanksMessage);
		}
	});

	/* ========================================================================
	 * Helper Functions
	 * ========================================================================
	 */

	const allowedHtmlTags = [
		'a',
		'blockquote',
		'br',
		'code',
		'del',
		'em',
		'h1',
		'h2',
		'h3',
		'h4',
		'h5',
		'h6',
		'hr',
		'li',
		'ol',
		'p',
		'pre',
		'strong',
		'table',
		'tbody',
		'td',
		'th',
		'thead',
		'tr',
		'ul',
	];

	/**
	 * Safely renders sanitized HTML into an element.
	 * @param {HTMLElement} element - The destination element.
	 * @param {string}      html    - Untrusted HTML.
	 * @return {void}
	 */
	function setSanitizedHtmlContent(element, html) {
		const sanitizedContent = window.DOMPurify.sanitize(String(html), {
			ALLOWED_TAGS: allowedHtmlTags,
			ALLOWED_ATTR: ['href', 'rel', 'target', 'title'],
			RETURN_DOM_FRAGMENT: true,
		});
		sanitizedContent.querySelectorAll('a').forEach(link => {
			const rawHref = link.getAttribute('href');
			if (!rawHref) {
				return;
			}
			try {
				const url = new URL(rawHref, window.location.href);
				if (url.protocol !== 'http:' && url.protocol !== 'https:') {
					link.removeAttribute('href');
					return;
				}
				link.href = url.href;
				link.rel = 'noopener noreferrer';
			} catch (error) {
				link.removeAttribute('href');
				handleError(error, 'sanitize_link', false);
			}
		});
		element.replaceChildren(sanitizedContent);
	}

	/**
	 * Safely renders Markdown into an element.
	 * @param {HTMLElement} element  - The destination element.
	 * @param {string}      markdown - Untrusted Markdown.
	 * @return {void}
	 */
	function setMarkdownContent(element, markdown) {
		setSanitizedHtmlContent(element, marked.parse(String(markdown)));
	}

	/**
	 * Adds a message to the chat UI.
	 * @param {string} text - The plain-text content of the message.
	 * @param {string} type - 'user', 'ai', or 'system'.
	 * @return {HTMLElement} The new message wrapper element.
	 */
	function addMessage(text, type) {
		const messageWrapper = document.createElement('div');
		messageWrapper.className = `fe-search-ai-message fe-search-ai-message-${type}`;
		const paragraph = document.createElement('p');
		paragraph.textContent = String(text);
		messageWrapper.appendChild(paragraph);
		messagesContainer.appendChild(messageWrapper);
		messagesContainer.scrollTop = messagesContainer.scrollHeight;
		return messageWrapper;
	}

	/**
	 * Appends reference links to an AI message.
	 * @param {HTMLElement} messageElement - The AI message element.
	 * @param {Array}       referencesList - Reference URLs.
	 * @return {void}
	 */
	function appendReferences(messageElement, referencesList) {
		if (!Array.isArray(referencesList) || referencesList.length === 0) {
			return;
		}

		const references = document.createElement('div');
		references.className = 'fe-search-ai-references';
		const heading = document.createElement('strong');
		heading.textContent = `${__('References', 'fe-search-ai')}:`;
		const list = document.createElement('ul');
		referencesList.forEach(reference => {
			try {
				const url = new URL(String(reference), window.location.href);
				if (url.protocol !== 'http:' && url.protocol !== 'https:') {
					return;
				}
				const item = document.createElement('li');
				const link = document.createElement('a');
				link.href = url.href;
				link.rel = 'noopener noreferrer';
				link.textContent = url.href;
				item.appendChild(link);
				list.appendChild(item);
			} catch (error) {
				handleError(error, 'append_reference', false);
			}
		});
		if (!list.hasChildNodes()) {
			return;
		}
		references.append(heading, list);
		messageElement.appendChild(references);
	}

	/**
	 * Restores the session history from sessionStorage into the visible chat UI.
	 * Also restores feedback buttons for assistant messages based on server logs.
	 *
	 * @return {void}
	 */
	async function restoreSessionHistory() {
		if (!Array.isArray(sessionHistory) || sessionHistory.length === 0) {
			return;
		}

		// Get session logs from server to check rating status
		const sessionLogs = await getSessionLogs();
		const logMap = new Map();
		const metricRatings = new Map();
		sessionLogs.forEach(log => {
			if (log.purpose === 'metrics') {
				if (log.metric_id) {
					metricRatings.set(`id:${log.metric_id}`, log.rating);
				}
				if (log.sequence_id) {
					metricRatings.set(`sequence:${log.sequence_id}`, log.rating);
				}
				return;
			}
			logMap.set(log.answer, {
				logId: log.id,
				rating: log.rating,
			});
		});
		const storedLogMap = new Map();
		safeExecute(() => {
			const storedLogs =
				JSON.parse(sessionStorage.getItem(FE_SEARCH_AI_CONFIG.STORAGE.SESSION_LOGS)) || [];
			storedLogs.forEach(entry => {
				if (entry && typeof entry.answer === 'string') {
					storedLogMap.set(entry.answer, entry);
				}
			});
		}, 'restoreSessionHistory.read_log_refs');

		sessionHistory.forEach(entry => {
			if (!entry || typeof entry.content !== 'string') {
				return;
			}

			if (entry.role === 'user') {
				addMessage(entry.content, 'user');
			} else if (entry.role === 'assistant') {
				// Assistant messages are stored as plain markdown text.
				const messageElement = addMessage('', 'ai');
				setMarkdownContent(messageElement, entry.content);
				appendReferences(messageElement, entry.references);

				// Check if this message has feedback target IDs and restore feedback UI.
				const logInfo = logMap.get(entry.content);
				const storedInfo = storedLogMap.get(entry.content);
				const refs = {
					logId: Number(storedInfo?.logId || logInfo?.logId) || 0,
					metricId: Number(storedInfo?.metricId) || 0,
				};
				if (refs.logId || refs.metricId) {
					let rating = logInfo?.rating;
					if (refs.metricId) {
						rating =
							metricRatings.get(`id:${refs.metricId}`) ??
							metricRatings.get(`sequence:${storedInfo?.sequenceId || ''}`) ??
							rating;
					}
					restoreFeedbackUI(messageElement, refs.logId, refs.metricId, rating);
				}
			} else if (entry.role === 'system') {
				addMessage(entry.content, 'system');
			}
		});
	}

	/**
	 * Restores feedback UI for a message based on rating status.
	 * @param {HTMLElement} messageElement - The message element to add feedback to.
	 * @param {number}      logId          - The conversation log ID for the feedback.
	 * @param {number}      metricId       - The content-free metric ID for the feedback.
	 * @param {string|null} rating         - The rating status ('1', '-1', '0', or null).
	 */
	function restoreFeedbackUI(messageElement, logId, metricId, rating) {
		// Only show thanks message if rating is explicitly set (1 or -1)
		if (rating === '1' || rating === '-1') {
			// Already rated - show thanks message
			const thanksMessage = document.createElement('span');
			thanksMessage.className = 'fe-search-ai-feedback-thanks';
			thanksMessage.textContent = __('Thank you for your feedback!', 'fe-search-ai');
			messageElement.appendChild(thanksMessage);
		} else {
			// Not rated yet (rating is null, 0, or undefined) - show feedback buttons
			const feedbackWrapper = document.createElement('div');
			feedbackWrapper.className = 'fe-search-ai-feedback';
			feedbackWrapper.innerHTML = `
				<button class="feedback-btn good" title="Good">
					<svg class="feedback-svg" xmlns="http://www.w3.org/2000/svg" height="20px" viewBox="0 0 24 24" width="20px" fill="currentColor"><path d="M0 0h24v24H0V0zm0 0h24v24H0V0z" fill="none"/><path d="M1 21h4V9H1v12zm22-11c0-1.1-.9-2-2-2h-6.31l.95-4.57.03-.32c0-.41-.17-.79-.44-1.06L14.17 1 7.59 7.59C7.22 7.95 7 8.45 7 9v10c0 1.1.9 2 2 2h9c.83 0 1.54-.5 1.84-1.22l3.02-7.05c.09-.23.14-.47.14-.73v-2z"/></svg>
				</button>
				<button class="feedback-btn bad" title="Bad">
					<svg class="feedback-svg" xmlns="http://www.w3.org/2000/svg" height="20px" viewBox="0 0 24 24" width="20px" fill="currentColor"><path d="M0 0h24v24H0V0zm0 0h24v24H0V0z" fill="none"/><path d="M15 3H6c-.83 0-1.54.5-1.84 1.22l-3.02 7.05c-.09.23-.14.47-.14.73v2c0 1.1.9 2 2 2h6.31l.95 4.57-.03.32c0 .41.17.79.44 1.06L9.83 23l6.59-6.59c.36-.36.58-.86.58-1.41V5c0-1.1-.9-2-2-2zm4 0v12h4V3h-4z"/></svg>
				</button>
			`;
			const goodButton = feedbackWrapper.querySelector('.good');
			const badButton = feedbackWrapper.querySelector('.bad');
			if (logId) {
				goodButton.dataset.logId = String(logId);
				badButton.dataset.logId = String(logId);
			}
			if (metricId) {
				goodButton.dataset.metricId = String(metricId);
				badButton.dataset.metricId = String(metricId);
			}
			goodButton.dataset.rating = FE_SEARCH_AI_CONFIG.CHAT.FEEDBACK_RATINGS.GOOD;
			badButton.dataset.rating = FE_SEARCH_AI_CONFIG.CHAT.FEEDBACK_RATINGS.BAD;
			messageElement.appendChild(feedbackWrapper);
		}
	}

	/**
	 * Logs interaction metadata and, when consented, conversation content via AJAX.
	 * @param {string}  question     - The user's question.
	 * @param {string}  answer       - The AI's full answer.
	 * @param {boolean} contextFound - Whether context was found.
	 * @param {string}  sequenceId   - The request's sequence ID for trace correlation.
	 * @return {Promise<Object|null>} Feedback target IDs for the interaction.
	 */
	async function logConversation(question, answer, contextFound, sequenceId) {
		const questionLength = typeof question === 'string' ? question.length : 0;
		const analyticsEnabled = isAnalyticsEnabled();
		const metricsEnabled = Boolean(privacyConfig.metrics_enabled);
		let mode = 'none';
		if (analyticsEnabled) {
			mode = 'analytics';
		} else if (privacyConfig.diagnostic_enabled) {
			mode = 'diagnostic';
		}
		if (mode === 'none' && !metricsEnabled) return null;

		return safeExecuteAsync(
			async () => {
				const response = await wpPost('fe_search_ai_log_query', {
					nonce: fe_search_ai_ajax_obj.nonce,
					session_id: sessionId,
					consent_token: getConsentToken(),
					question: analyticsEnabled ? question : '',
					question_length: questionLength,
					answer: analyticsEnabled ? answer : '',
					answer_length:
						typeof answer === 'string' ? answer.replace(/<|>/g, '').length : 0,
					context_found: contextFound ? '1' : '0',
					sequence_id: sequenceId || '',
					analytics_disabled:
						getAnalyticsMode() === 'opt_out' && !analyticsEnabled ? '1' : '0',
				});

				if (response.success && response.data) {
					const refs = {
						logId: Number(response.data.log_id) || 0,
						metricId: Number(response.data.metric_id) || 0,
						sequenceId: sequenceId || '',
					};
					if (refs.logId || refs.metricId) {
						saveLogRefsToSession(refs, question, answer);
						return refs;
					}
				}
				return null;
			},
			'logConversation',
			null
		);
	}

	/**
	 * Saves feedback target IDs and conversation data to sessionStorage for restoration.
	 * @param {Object} refs     - Feedback target IDs from the server.
	 * @param {string} question - The user's question.
	 * @param {string} answer   - The AI's answer.
	 */
	function saveLogRefsToSession(refs, question, answer) {
		safeExecute(() => {
			const sessionLogs =
				JSON.parse(sessionStorage.getItem(FE_SEARCH_AI_CONFIG.STORAGE.SESSION_LOGS)) || [];
			sessionLogs.push({
				logId: Number(refs?.logId) || 0,
				metricId: Number(refs?.metricId) || 0,
				sequenceId: refs?.sequenceId || '',
				question,
				answer,
				timestamp: Date.now(),
			});
			sessionStorage.setItem(
				FE_SEARCH_AI_CONFIG.STORAGE.SESSION_LOGS,
				JSON.stringify(sessionLogs)
			);
		}, 'saveLogRefsToSession');
	}

	/**
	 * Retrieves session logs from the server for feedback restoration.
	 * @return {Promise<Array>} Array of log objects with rating information.
	 */
	async function getSessionLogs() {
		return safeExecuteAsync(
			async () => {
				const response = await wpPost('fe_search_ai_get_session_logs', {
					nonce: fe_search_ai_ajax_obj.nonce,
					session_id: sessionId,
					consent_token: getConsentToken(),
				});

				if (response.success && response.data && response.data.logs) {
					return response.data.logs;
				}
				return [];
			},
			'getSessionLogs',
			[]
		);
	}

	/**
	 * Configure typing animation speed based on the PHP setting.
	 *
	 * Map the animation_speed (1–10) value to both
	 * the number of characters per tick and the tick interval
	 * so that:
	 * - 1 feels very slow, typing one character at a time
	 * - 10 feels almost instantaneous, outputting large chunks at once.
	 */
	function configureTypingSpeed() {
		let speed =
			fe_search_ai_ajax_obj.animation_speed || FE_SEARCH_AI_CONFIG.ANIMATION.DEFAULT_SPEED;
		if (typeof speed !== 'number') {
			speed = parseInt(speed, 10) || FE_SEARCH_AI_CONFIG.ANIMATION.DEFAULT_SPEED;
		}
		// Clamp to [1, 10]
		speed = Math.max(
			FE_SEARCH_AI_CONFIG.ANIMATION.MIN_SPEED,
			Math.min(FE_SEARCH_AI_CONFIG.ANIMATION.MAX_SPEED, speed)
		);

		// Default to the normal mode (rendering the queue in small chunks).
		typingImmediate = false;

		// --- Interval configuration ---
		// 1–3: Manually tuned for a natural feel (always 1 char, but different tempo)
		//  1 => ~160ms, 2 => ~110ms, 3 => ~70ms
		// 4–9: Linearly interpolate from the value at 3 to the fast value at 9 (~25ms)
		if (speed <= 3) {
			typingInterval = FE_SEARCH_AI_CONFIG.ANIMATION.INTERVALS[speed];
		} else if (speed < 10) {
			// Normalize speed 4..9 to 0..1 and interpolate 70ms -> 25ms.
			// Use an easing curve so it accelerates more in the higher range.
			const fastRatioLinear = (speed - 3) / 6; // 4..9 => 1/6..1
			const fastRatio = Math.pow(fastRatioLinear, 1.5); // 4,5,6 are slower, 7–9 accelerate quickly
			const startInterval = FE_SEARCH_AI_CONFIG.ANIMATION.INTERVALS[3]; // Equivalent to speed=3
			const endInterval = FE_SEARCH_AI_CONFIG.ANIMATION.FAST_END_INTERVAL; // Equivalent to speed=9
			typingInterval = Math.round(startInterval - (startInterval - endInterval) * fastRatio);
		} else {
			// speed=10: Handled as "immediate mode", but keep a minimum value as a fallback.
			typingInterval = FE_SEARCH_AI_CONFIG.ANIMATION.IMMEDIATE_INTERVAL;
		}

		// --- Characters-per-tick configuration ---
		// 1–3: Always 1 character per tick
		// 4–9: Linearly increase from 2 characters up to ~15 characters at speed 9
		// 10: Immediate mode (render the entire queue at once)
		if (speed === FE_SEARCH_AI_CONFIG.ANIMATION.MAX_SPEED) {
			typingImmediate = true;
			typingCharsPerTick = FE_SEARCH_AI_CONFIG.ANIMATION.IMMEDIATE_CHARS;
		} else if (speed <= 3) {
			typingCharsPerTick = 1;
		} else {
			// Normalize speed 4..9 to 0..1 and linearly increase from 2 to 15 characters.
			const charsRatio = (speed - 4) / 5; // 4..9 => 0..1
			const minChars = FE_SEARCH_AI_CONFIG.ANIMATION.MIN_CHARS_FAST; // About 2 characters at speed=4
			const maxChars = FE_SEARCH_AI_CONFIG.ANIMATION.MAX_CHARS_FAST;
			const rawChars = minChars + (maxChars - minChars) * charsRatio;
			typingCharsPerTick = Math.max(1, Math.round(rawChars));
		}
	}

	// Build the typing speed table from the settings once at initialization.
	configureTypingSpeed();

	// Restore previous session history into the chat UI so that
	// conversations persist across page navigations.
	restoreSessionHistory();

	/**
	 * Renders the typing animation queue.
	 */
	function renderQueue() {
		if (
			currentAiMessageElement &&
			currentAiMessageElement.querySelector('.fe-search-ai-spinner') &&
			characterQueue.length > 0
		) {
			currentAiMessageElement.replaceChildren();
		}
		if (characterQueue.length === 0) return;

		// In immediate mode, render the entire queue at once.
		const takeCount = typingImmediate ? characterQueue.length : typingCharsPerTick;
		const stringsToRender = characterQueue.splice(0, takeCount);
		const textToRender = stringsToRender.join('');
		fullResponse += textToRender;

		setMarkdownContent(currentAiMessageElement, fullResponse);
		messagesContainer.scrollTop = messagesContainer.scrollHeight;
	}

	/**
	 * Starts the rendering interval for the typing animation.
	 */
	function startRenderingQueue() {
		clearInterval(renderInterval);
		renderInterval = setInterval(renderQueue, typingInterval);
	}

	/**
	 * Waits for the character queue to be empty.
	 * @return {Promise<void>}
	 */
	function waitForQueueToEmpty() {
		return new Promise(resolve => {
			const interval = setInterval(() => {
				if (characterQueue.length === 0) {
					clearInterval(interval);
					resolve();
				}
			}, FE_SEARCH_AI_CONFIG.INTERVALS.QUEUE_CHECK);
		});
	}

	/**
	 * Disables the chat form.
	 */
	function disableForm() {
		input.disabled = true;
		form.querySelector('button[type="submit"]').disabled = true;
	}

	/**
	 * Enables the chat form.
	 */
	function enableForm() {
		input.disabled = false;
		form.querySelector('button[type="submit"]').disabled = false;
		activeAbortController = null;
		hideStopControl();
		input.focus();
	}

	/**
	 * Replaces the submit button with the stop button while a response streams.
	 */
	function showStopControl() {
		if (!stopBtn) return;
		form.querySelector('button[type="submit"]')?.classList.add('hidden');
		stopBtn.classList.remove('hidden');
	}

	/**
	 * Restores the submit button once a response finishes or is aborted.
	 */
	function hideStopControl() {
		if (!stopBtn) return;
		stopBtn.classList.add('hidden');
		form.querySelector('button[type="submit"]')?.classList.remove('hidden');
	}

	/**
	 * Handles fetch or stream errors.
	 * @param {Error} error - The error object.
	 */
	function handleStreamError(error) {
		clearInterval(renderInterval);
		if (currentAiMessageElement) {
			let message = __('An error occurred. Please try again.', 'fe-search-ai');
			if (error && error.message === 'rate_limit') {
				if (
					typeof fe_search_ai_ajax_obj !== 'undefined' &&
					fe_search_ai_ajax_obj.rate_limit_message
				) {
					message = fe_search_ai_ajax_obj.rate_limit_message;
				} else {
					message = __('Rate limit exceeded. Please try again later.', 'fe-search-ai');
				}
			}
			addMessage(message, 'system');
		}
		enableForm();
	}
}

// Auto-run the initializer.
if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', initFEAIChat);
} else {
	// DOM is already ready.
	initFEAIChat();
}
