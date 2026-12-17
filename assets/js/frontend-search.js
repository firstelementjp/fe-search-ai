/**
 * FE Search AI - AI Search Mode frontend integration.
 *
 * Enhances WordPress search forms with an "AI Mode" toggle. When the toggle
 * is on, form submission is intercepted and the hybrid search pipeline runs
 * via the streaming REST endpoint: the ranked result list is rendered first,
 * followed by the AI answer which streams in above it.
 *
 * @since 1.6.0
 */

/* global fe_search_ai_search_obj, marked, DOMPurify */

(function () {
	'use strict';

	if (typeof fe_search_ai_search_obj === 'undefined') {
		return;
	}

	const config = fe_search_ai_search_obj;
	const labels = config.labels || {};
	const CONSENT_STORAGE_KEY = 'fe_search_ai_user_consented';
	const STREAM_DATA_PREFIX = 'data: ';
	const enhancedForms = new WeakSet();
	const abortControllers = new WeakMap();

	/**
	 * Reads the stored privacy consent token, shared with the chat UI.
	 *
	 * @return {string} The consent token or an empty string.
	 */
	function getConsentToken() {
		try {
			const raw = localStorage.getItem(CONSENT_STORAGE_KEY);
			if (!raw) {
				return '';
			}
			const parsed = JSON.parse(raw);
			return parsed && parsed.token ? String(parsed.token) : '';
		} catch (e) {
			return '';
		}
	}

	/**
	 * Finds all search forms that should be enhanced.
	 *
	 * @return {HTMLFormElement[]} The list of target forms.
	 */
	function findSearchForms() {
		const forms = new Set();
		document
			.querySelectorAll('form[data-fe-search-ai-search]')
			.forEach(form => forms.add(form));
		if (config.auto_detect) {
			document.querySelectorAll('form input[name="s"]').forEach(input => {
				const form = input.closest('form');
				if (form) {
					forms.add(form);
				}
			});
		}
		return Array.from(forms);
	}

	/**
	 * Builds the AI mode toggle element.
	 *
	 * @param {boolean} checked Whether the toggle starts in the on position.
	 * @return {HTMLLabelElement} The toggle label element.
	 */
	function buildToggle(checked) {
		const label = document.createElement('label');
		label.className = 'fe-search-ai-search-toggle';

		const input = document.createElement('input');
		input.type = 'checkbox';
		input.className = 'fe-search-ai-search-toggle-input';
		input.checked = checked;

		const slider = document.createElement('span');
		slider.className = 'fe-search-ai-search-toggle-slider';
		slider.setAttribute('aria-hidden', 'true');

		const text = document.createElement('span');
		text.className = 'fe-search-ai-search-toggle-label';
		text.textContent = labels.ai_mode || 'AI Mode';

		label.appendChild(input);
		label.appendChild(slider);
		label.appendChild(text);
		label._feSearchAiInput = input;
		return label;
	}

	/**
	 * Enhances a single search form with the toggle and submit interception.
	 *
	 * @param {HTMLFormElement} form The form to enhance.
	 */
	function enhanceForm(form) {
		if (enhancedForms.has(form)) {
			return;
		}
		enhancedForms.add(form);

		const toggle = buildToggle(!!config.default_on);
		form.appendChild(toggle);
		const toggleInput = toggle._feSearchAiInput;

		const container = document.createElement('div');
		container.className = 'fe-search-ai-search-results';
		container.hidden = true;
		form.insertAdjacentElement('afterend', container);

		form.addEventListener('submit', event => {
			if (!toggleInput.checked) {
				// AI mode off: fall through to the standard search navigation.
				return;
			}
			const input = form.querySelector('input[name="s"]');
			const query = input ? input.value.trim() : '';
			if (!query) {
				return;
			}
			event.preventDefault();
			runSearch(query, container);
		});
	}

	/**
	 * Creates the static skeleton (answer area on top, results below) so
	 * content arriving later does not cause layout shifts.
	 *
	 * @param {HTMLElement} container The results container.
	 * @return {{answerBody: HTMLElement, resultList: HTMLElement, status: HTMLElement}} The skeleton elements.
	 */
	function buildSkeleton(container) {
		container.innerHTML = '';

		const status = document.createElement('div');
		status.className = 'fe-search-ai-search-status';
		status.textContent = labels.searching || 'Searching…';
		container.appendChild(status);

		const answer = document.createElement('div');
		answer.className = 'fe-search-ai-search-answer';

		const answerHeading = document.createElement('h3');
		answerHeading.className = 'fe-search-ai-search-answer-heading';
		answerHeading.textContent = labels.answer || 'AI Answer';
		answer.appendChild(answerHeading);

		const answerBody = document.createElement('div');
		answerBody.className = 'fe-search-ai-search-answer-body';
		const generating = document.createElement('span');
		generating.className = 'fe-search-ai-search-answer-generating';
		generating.textContent = labels.generating || 'Generating answer…';
		answerBody.appendChild(generating);
		answer.appendChild(answerBody);
		container.appendChild(answer);

		const resultHeading = document.createElement('h3');
		resultHeading.className = 'fe-search-ai-search-result-heading';
		resultHeading.textContent = labels.result_label || 'Search Results';
		resultHeading.hidden = true;
		container.appendChild(resultHeading);

		const resultList = document.createElement('ul');
		resultList.className = 'fe-search-ai-search-result-list';
		container.appendChild(resultList);
		resultList._feSearchAiHeading = resultHeading;

		return { answerBody, resultList, status, answer, resultHeading };
	}

	/**
	 * Renders the ranked result list.
	 *
	 * @param {HTMLElement} resultList    The list element.
	 * @param {HTMLElement} resultHeading The results heading element.
	 * @param {Array}       results       The result items.
	 */
	function renderResults(resultList, resultHeading, results) {
		resultList.innerHTML = '';
		if (!Array.isArray(results) || results.length === 0) {
			resultHeading.hidden = true;
			const empty = document.createElement('li');
			empty.className = 'fe-search-ai-search-result-empty';
			empty.textContent = labels.no_results || 'No results found.';
			resultList.appendChild(empty);
			return;
		}
		resultHeading.hidden = false;
		results.forEach(item => {
			const li = document.createElement('li');
			li.className = 'fe-search-ai-search-result-item';

			const link = document.createElement('a');
			link.className = 'fe-search-ai-search-result-link';
			link.href = item.permalink || '#';
			link.textContent = item.title || item.permalink || '';
			li.appendChild(link);

			if (item.excerpt) {
				const excerpt = document.createElement('p');
				excerpt.className = 'fe-search-ai-search-result-excerpt';
				excerpt.textContent = item.excerpt;
				li.appendChild(excerpt);
			}
			resultList.appendChild(li);
		});
	}

	/**
	 * Runs the AI search for the given query and renders the two-phase output.
	 *
	 * @param {string}      query     The search query.
	 * @param {HTMLElement} container The results container.
	 */
	function runSearch(query, container) {
		const previous = abortControllers.get(container);
		if (previous) {
			previous.abort();
		}
		const controller = new AbortController();
		abortControllers.set(container, controller);

		container.hidden = false;
		const skeleton = buildSkeleton(container);
		const streamUrl = new URL(config.rest_url);
		if (config.rest_lang) {
			streamUrl.searchParams.set('lang', config.rest_lang);
		}

		let answerText = '';
		let streamFinished = false;
		let serverError = '';

		fetch(streamUrl.toString(), {
			method: 'POST',
			signal: controller.signal,
			headers: {
				'X-WP-Nonce': config.rest_nonce,
				'X-FE-AI-Consent': getConsentToken(),
			},
			body: new URLSearchParams({
				question: query,
				history: JSON.stringify([]),
				search_mode: '1',
			}),
		})
			.then(response => {
				if (!response.ok) {
					throw new Error('request_failed_' + response.status);
				}
				if (!response.body || typeof response.body.getReader !== 'function') {
					throw new Error('stream_unsupported');
				}

				const reader = response.body.getReader();
				const decoder = new TextDecoder();
				let buffer = '';

				/**
				 * Handles one parsed SSE payload.
				 *
				 * @param {Object} jsonData The parsed event payload.
				 */
				function handleEvent(jsonData) {
					if (jsonData.results) {
						skeleton.status.hidden = true;
						renderResults(
							skeleton.resultList,
							skeleton.resultHeading,
							jsonData.results
						);
					}
					if (jsonData.text) {
						answerText += jsonData.text;
						skeleton.answerBody.textContent = answerText;
					}
					if (jsonData.error) {
						serverError = String(jsonData.error);
					}
				}

				/**
				 * Finalizes the answer area with rendered markdown.
				 */
				function finalizeAnswer() {
					if (!answerText) {
						return;
					}
					if (typeof marked !== 'undefined' && typeof DOMPurify !== 'undefined') {
						skeleton.answerBody.innerHTML = DOMPurify.sanitize(
							marked.parse(answerText)
						);
					} else {
						skeleton.answerBody.textContent = answerText;
					}
				}

				/**
				 * Processes the buffered SSE data chunk by chunk.
				 */
				function processBuffer() {
					const parts = buffer.split('\n\n');
					buffer = parts.pop();
					parts.forEach(part => {
						const line = part.trim();
						if (!line.startsWith(STREAM_DATA_PREFIX)) {
							return;
						}
						const dataContent = line.substring(STREAM_DATA_PREFIX.length).trim();
						if (!dataContent || dataContent === '[DONE]') {
							if (dataContent === '[DONE]') {
								streamFinished = true;
							}
							return;
						}
						try {
							handleEvent(JSON.parse(dataContent));
						} catch (parseError) {
							// Ignore malformed events; the stream continues.
						}
					});
				}

				/**
				 * Pumps the stream reader recursively.
				 *
				 * @return {Promise} Resolves when the stream is exhausted.
				 */
				function pump() {
					return reader.read().then(({ done, value }) => {
						if (done) {
							processBuffer();
							finalizeAnswer();
							skeleton.status.hidden = true;
							if (serverError) {
								const errorEl = document.createElement('div');
								errorEl.className = 'fe-search-ai-search-error';
								errorEl.textContent = serverError;
								container.appendChild(errorEl);
							}
							return;
						}
						buffer += decoder.decode(value, { stream: true });
						processBuffer();
						return pump();
					});
				}

				return pump();
			})
			.catch(error => {
				if (error && error.name === 'AbortError') {
					return;
				}
				skeleton.status.hidden = true;
				if (!streamFinished) {
					const errorEl = document.createElement('div');
					errorEl.className = 'fe-search-ai-search-error';
					errorEl.textContent = serverError || labels.error || 'An error occurred.';
					container.appendChild(errorEl);
				}
			});
	}

	document.addEventListener('DOMContentLoaded', function () {
		findSearchForms().forEach(enhanceForm);
	});
})();
