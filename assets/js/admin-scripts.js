/**
 * FE Search AI Admin Scripts
 *
 * This file handles all the JavaScript functionality for the plugin's admin
 * settings page, including AJAX-based synchronization, API tests, and UI interactions
 * like tab navigation and CodeMirror initialization.
 *
 * @package
 * @since   1.0.0
 */

/* global Pickr, ajaxurl, fe_search_ai_sync_obj, CodeMirror */

document.addEventListener('DOMContentLoaded', () => {
	// Initialize WordPress internationalization functions.
	// Use wp.i18n with proper domain for translations.
	const { __ } = window.wp.i18n || { __: text => text };

	// ==========================================================================
	// DOM Element Caching
	// ==========================================================================
	const progressContainer = document.querySelector('#fe_search_ai_progress_container');
	const progressBar = document.querySelector('#fe_search_ai_progress_bar');
	const statusDiv = document.querySelector('#fe_search_ai_sync_status');
	const statusSpinner = statusDiv?.querySelector('.spin');
	const statusText = statusDiv?.querySelector('.status-text');
	const deleteButton = document.querySelector('#fe_search_ai_delete_vectors_button');
	const deleteStatus = document.querySelector('#fe_search_ai_delete_status');
	const deleteLogsButton = document.querySelector('#fe_search_ai_delete_system_logs_button');
	const deleteLogsStatus = document.querySelector('#fe_search_ai_delete_logs_status');
	const deleteTracesButton = document.querySelector(
		'#fe_search_ai_delete_retrieval_traces_button'
	);
	const deleteTracesStatus = document.querySelector('#fe_search_ai_delete_traces_status');
	const deleteConversationLogsButton = document.querySelector(
		'#fe_search_ai_delete_conversation_logs_button'
	);
	const deleteConversationLogsStatus = document.querySelector(
		'#fe_search_ai_delete_conversation_logs_status'
	);
	const deleteMetricsButton = document.querySelector('#fe_search_ai_delete_metrics_button');
	const deleteMetricsStatus = document.querySelector('#fe_search_ai_delete_metrics_status');
	const deleteEvaluationItemsButton = document.querySelector(
		'#fe_search_ai_delete_evaluation_items_button'
	);
	const deleteEvaluationItemsStatus = document.querySelector(
		'#fe_search_ai_delete_evaluation_items_status'
	);
	const tabsWrapper = document.querySelector('.nav-tab-wrapper');
	const hybridSearchCheckbox = document.querySelector('#fe_search_ai_hybrid_search');
	const vectorStoreCheckboxes = document.querySelectorAll('.fe-search-ai-vector-store-checkbox');
	const cancelSyncBtn = document.querySelector('#fe_search_ai_cancel_sync');
	const unsavedSyncNotice = document.querySelector('#fe_search_ai_unsaved_notice');
	const settingsForm = document.querySelector('form[action="options.php"]');

	// ==========================================================================
	// Variables
	// ==========================================================================
	let postIDsToSync = []; // Holds the list of post IDs for the batch sync process.
	let syncCancelled = false; // Set by the cancel button to stop the batch loop.
	let syncAbortController = null; // Aborts the in-flight batch request.
	let settingsDirty = false; // True when the settings form has unsaved changes.

	// ==========================================================================
	// Helper Functions
	// ==========================================================================

	/**
	 * A simple wrapper for WordPress AJAX calls using the Fetch API.
	 *
	 * @param {string} action - The wp_ajax_{action} hook to target.
	 * @param {Object} data   - Additional data to send in the request body.
	 * @return {Promise<Object>} A promise that resolves to the JSON response.
	 */
	async function wpPost(action, data = {}) {
		const formData = new URLSearchParams({ action, ...data });
		const response = await fetch(ajaxurl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: formData,
		});

		return response.json();
	}

	/**
	 * Syncs vector storage checkboxes with the hybrid search setting.
	 *
	 * @return {void}
	 */
	function syncHybridSearchStorageState() {
		if (!hybridSearchCheckbox || !vectorStoreCheckboxes.length) {
			return;
		}

		vectorStoreCheckboxes.forEach(checkbox => {
			if (hybridSearchCheckbox.checked) {
				checkbox.checked = true;
				checkbox.disabled = true;
			} else {
				checkbox.disabled = false;
			}
		});
	}

	syncHybridSearchStorageState();
	hybridSearchCheckbox?.addEventListener('change', syncHybridSearchStorageState);

	// Color Picker (Pickr) Initialization
	if (typeof Pickr !== 'undefined') {
		const colorPickers = document.querySelectorAll('.fe-search-ai-color-picker');
		colorPickers.forEach(container => {
			const targetId = container.dataset.targetInput;
			const defaultColor = container.dataset.defaultColor || '#0073aa';
			const input = targetId ? document.getElementById(targetId) : null;

			if (!input) {
				return;
			}

			const initialColor = input.value || defaultColor;
			const pickr = Pickr.create({
				el: container,
				theme: 'classic',
				default: initialColor,
				components: {
					// Main components
					preview: true,
					opacity: false,
					hue: true,

					// Input / interaction
					interaction: {
						hex: true,
						rgba: false,
						hsla: false,
						hsva: false,
						cmyk: false,
						input: true,
						save: true,
						clear: true,
					},
				},
			});

			// Sync Pickr -> input + container
			pickr.on('change', color => {
				if (color) {
					const hex = color.toHEXA().toString();
					input.value = hex;
					container.style.backgroundColor = hex;
				}
			});

			pickr.on('save', (color, instance) => {
				if (color) {
					const hex = color.toHEXA().toString();
					input.value = hex;
					container.style.backgroundColor = hex;
				} else {
					input.value = '';
					container.style.backgroundColor = '';
				}
				instance.hide();
			});

			pickr.on('clear', instance => {
				input.value = '';
				container.style.backgroundColor = '';
				instance.hide();
			});

			// Initial color
			if (initialColor) {
				try {
					pickr.setColor(initialColor);
					container.style.backgroundColor = initialColor;
				} catch (e) {}
			}
		});
	}

	// Show/hide the bubble gradient options based on the gradient checkbox.
	const bubbleGradientToggle = document.getElementById('fe_search_ai_bubble_gradient');
	const bubbleGradientOptions = document.getElementById('fe_search_ai_bubble_gradient_options');
	if (bubbleGradientToggle && bubbleGradientOptions) {
		const syncBubbleGradientOptions = () => {
			bubbleGradientOptions.style.display = bubbleGradientToggle.checked ? '' : 'none';
		};
		syncBubbleGradientOptions();
		bubbleGradientToggle.addEventListener('change', syncBubbleGradientOptions);
	}

	// ==========================================================================
	// Manual Synchronization
	// ==========================================================================

	const rebuildBtn = document.querySelector('#fe_search_ai_start_sync');
	const smartSyncBtn = document.querySelector('#fe_search_ai_smart_sync');

	/**
	 * Restores the sync UI to its idle state after completion, error, or cancel.
	 *
	 * Sync buttons stay disabled while the settings form has unsaved changes,
	 * because sync reads the saved options rather than the current form inputs.
	 *
	 * @return {void}
	 */
	function finishSyncUI() {
		rebuildBtn.disabled = settingsDirty;
		smartSyncBtn.disabled = settingsDirty;
		statusSpinner.style.display = 'none';
		if (cancelSyncBtn) {
			cancelSyncBtn.style.display = 'none';
		}
	}

	/**
	 * Displays the cancelled-sync status message with the processed count.
	 *
	 * @param {number} processed  Number of posts processed before cancellation.
	 * @param {number} totalPosts Total number of posts that were scheduled.
	 * @return {void}
	 */
	function showCancelledStatus(processed, totalPosts) {
		statusText.innerHTML = `<strong style="color:#d63638;">${fe_search_ai_sync_obj.i18n.sync_cancelled} (${processed} / ${totalPosts} ${fe_search_ai_sync_obj.i18n.items})</strong>`;
		finishSyncUI();
	}

	/**
	 * Initiates a sync process (either full rebuild or smart sync).
	 *
	 * @param {string} action              The AJAX action to call.
	 * @param {string} confirmationMessage The message to display in the confirm() dialog.
	 * @return {void}
	 */
	async function startSyncProcess(action, confirmationMessage) {
		if (settingsDirty) {
			return;
		}

		// eslint-disable-next-line no-alert
		if (!confirm(confirmationMessage)) {
			return;
		}

		syncCancelled = false;
		syncAbortController = null;

		// Disable both buttons to prevent multiple clicks.
		rebuildBtn.disabled = true;
		smartSyncBtn.disabled = true;
		if (cancelSyncBtn) {
			cancelSyncBtn.disabled = false;
			cancelSyncBtn.style.display = 'inline-block';
		}
		statusSpinner.style.display = 'inline-block';
		statusText.textContent = fe_search_ai_sync_obj.i18n.preparing_sync;
		progressContainer.style.display = 'block';
		progressBar.style.width = '0%';
		progressBar.textContent = '0%';

		try {
			const response = await wpPost(action, {
				nonce: fe_search_ai_sync_obj.nonce,
			});

			if (!response.success) {
				// If the backend sends an error (like settings changed), display it.
				throw new Error(response.data.message || 'Failed to start sync.');
			}

			const { total_pages, total_posts, post_ids, batch_size } = response.data;
			postIDsToSync = post_ids;

			if (syncCancelled) {
				showCancelledStatus(0, total_posts);
			} else if (total_pages > 0) {
				processBatch(1, total_pages, total_posts, batch_size);
			} else {
				statusText.textContent = fe_search_ai_sync_obj.i18n.no_posts_to_sync;
				finishSyncUI();
			}
		} catch (error) {
			if (syncCancelled) {
				showCancelledStatus(0, postIDsToSync.length);
				return;
			}
			statusText.innerHTML = `<span style="color:red;">${fe_search_ai_sync_obj.i18n.error} ${error.message}</span>`;
			finishSyncUI();
		}
	}

	// Bind the cancel button: set the flag and abort the in-flight request.
	cancelSyncBtn?.addEventListener('click', e => {
		e.preventDefault();
		syncCancelled = true;
		cancelSyncBtn.disabled = true;
		syncAbortController?.abort();
	});

	// Bind click events for manual synchronization buttons.
	rebuildBtn?.addEventListener('click', e => {
		e.preventDefault();
		startSyncProcess('fe_search_ai_start_sync', fe_search_ai_sync_obj.i18n.confirm_rebuild);
	});

	smartSyncBtn?.addEventListener('click', e => {
		e.preventDefault();
		startSyncProcess(
			'fe_search_ai_start_smart_sync',
			fe_search_ai_sync_obj.i18n.confirm_smart_sync
		);
	});

	/**
	 * Marks the settings form as dirty on genuine user edits and disables the
	 * sync buttons. Sync reads the saved options, so running it against unsaved
	 * form values would use stale settings. Programmatic changes (e.g. color
	 * pickers on init) fire untrusted events and are ignored.
	 *
	 * @param {Event} event The input/change event.
	 * @return {void}
	 */
	function markSettingsDirty(event) {
		if (!event.isTrusted || settingsDirty) {
			return;
		}
		settingsDirty = true;
		rebuildBtn.disabled = true;
		smartSyncBtn.disabled = true;
		if (unsavedSyncNotice) {
			unsavedSyncNotice.style.display = 'inline';
		}
	}

	settingsForm?.addEventListener('input', markSettingsDirty);
	settingsForm?.addEventListener('change', markSettingsDirty);

	/**
	 * Processes a single batch of posts during synchronization.
	 *
	 * @param {number} currentPage The current batch page.
	 * @param {number} totalPages  The total number of batch pages.
	 * @param {number} totalPosts  The total number of posts to sync.
	 * @param {number} batch_size  Number of posts to process in each batch.
	 * @return {void}
	 */
	async function processBatch(currentPage, totalPages, totalPosts, batch_size) {
		const processed = Math.min((currentPage - 1) * batch_size, totalPosts);

		if (syncCancelled) {
			showCancelledStatus(processed, totalPosts);
			return;
		}

		const progress = totalPosts ? Math.round((processed / totalPosts) * 100) : 0;

		progressBar.style.width = `${progress}%`;
		progressBar.textContent = `${progress}%`;
		statusText.textContent = `${fe_search_ai_sync_obj.i18n.processing_posts} (${processed} / ${totalPosts})`;
		statusSpinner.style.display = 'inline-block';

		let responseText = '';
		try {
			const formData = new URLSearchParams({
				action: 'fe_search_ai_process_batch',
				nonce: fe_search_ai_sync_obj.nonce,
				page: currentPage,
				post_ids: JSON.stringify(postIDsToSync),
			});

			syncAbortController = new AbortController();
			responseText = await (
				await fetch(ajaxurl, {
					method: 'POST',
					body: formData,
					signal: syncAbortController.signal,
				})
			).text();

			const response = JSON.parse(responseText);
			if (response.success) {
				if (response.data && response.data.message === 'No more posts to process.') {
					progressBar.style.width = '100%';
					progressBar.textContent = '100%';
					statusText.innerHTML = `<strong style="color:green;">${fe_search_ai_sync_obj.i18n.sync_complete} (${totalPosts} ${fe_search_ai_sync_obj.i18n.items})</strong>`;

					finishSyncUI();

					await wpPost('fe_search_ai_update_sync_timestamp', {
						nonce: fe_search_ai_sync_obj.nonce,
					});

					await wpPost('fe_search_ai_update_settings_hash', {
						nonce: fe_search_ai_sync_obj.nonce,
					});

					location.reload();
					return;
				}

				if (currentPage >= totalPages) {
					progressBar.style.width = '100%';
					progressBar.textContent = '100%';
					statusText.innerHTML = `<strong style="color:green;">${fe_search_ai_sync_obj.i18n.sync_complete} (${totalPosts} ${fe_search_ai_sync_obj.i18n.items})</strong>`;

					finishSyncUI();

					await wpPost('fe_search_ai_update_sync_timestamp', {
						nonce: fe_search_ai_sync_obj.nonce,
					});

					await wpPost('fe_search_ai_update_settings_hash', {
						nonce: fe_search_ai_sync_obj.nonce,
					});

					location.reload();
					return;
				}

				await processBatch(currentPage + 1, totalPages, totalPosts, batch_size);
				return;
			}

			throw new Error(response.data.message || 'Batch processing failed.');
		} catch (error) {
			if (syncCancelled || 'AbortError' === error.name) {
				showCancelledStatus(processed, totalPosts);
				return;
			}
			if (error instanceof SyntaxError) {
				// eslint-disable-next-line no-console
				console.error('Failed to parse JSON. See the raw response above for details.');
			}
			statusText.innerHTML = `<span style="color:red;">${fe_search_ai_sync_obj.i18n.batch_error} ${currentPage}.</span>`;

			finishSyncUI();
		}
	}

	// ==========================================================================
	// Client-side validation for Privacy Opt-in (Pro)
	// ==========================================================================

	// Before submitting the settings form, ensure that if the Pro opt-in checkbox
	// is enabled, both Terms of Service and Privacy Policy pages are selected.
	if (settingsForm) {
		settingsForm.addEventListener('submit', e => {
			const consentCheckbox = document.querySelector(
				'input[name="fe_search_ai_pro_settings[privacy][enable_consent]"]'
			);
			if (!consentCheckbox || !consentCheckbox.checked) {
				return;
			}

			const termsSelect = document.querySelector(
				'select[name="fe_search_ai_settings[display][links][terms_page_id]"]'
			);
			const privacySelect = document.querySelector(
				'select[name="fe_search_ai_settings[display][links][privacy_page_id]"]'
			);

			const termsVal = termsSelect ? termsSelect.value : '0';
			const privacyVal = privacySelect ? privacySelect.value : '0';
			if ('0' === termsVal || '0' === privacyVal) {
				e.preventDefault();
				// eslint-disable-next-line no-alert
				alert(fe_search_ai_sync_obj.i18n.consent_pages_required);
			}
		});
	}

	// ==========================================================================
	// UI Interactions
	// ==========================================================================

	// --- API Key Test Buttons ---
	document.querySelectorAll('.fe-search-ai-test-api').forEach(button => {
		button.addEventListener('click', async () => {
			const provider = button.dataset.provider;
			const apiKeyId = button.dataset.apiKeyId || `fe_search_ai_${provider}_api_key`; // Build the default input ID
			const endpointId = button.dataset.endpointId;
			const apiKeyInput = document.getElementById(apiKeyId);
			const apiKey = apiKeyInput ? apiKeyInput.value : '';

			if (!apiKey) {
				// Even if the API key is empty, do not warn for endpoint tests (the key may not be required)
				if (!endpointId) {
					// eslint-disable-next-line no-alert
					alert(__('Please enter an API key.', 'fe-search-ai'));
					return;
				}
			}

			const spinner = button.parentElement.querySelector('.spinner');
			const status = button.parentElement.querySelector('.fe-search-ai-api-status');

			spinner.style.visibility = 'visible';
			status.textContent = '';

			// Prepare the data to send via AJAX
			const postData = {
				nonce: fe_search_ai_sync_obj.nonce,
				provider,
				api_key: apiKey,
			};

			// If an endpoint ID is provided, also include its value in the data
			if (endpointId) {
				const endpointInput = document.getElementById(endpointId);
				if (endpointInput) {
					postData.endpoint = endpointInput.value;
				}
			}

			// If a model ID is provided, also include its value in the data
			const modelId = button.dataset.modelId;
			if (modelId) {
				const modelInput = document.getElementById(modelId);
				if (modelInput) {
					postData.model = modelInput.value;
				}
			}

			try {
				const response = await wpPost('fe_search_ai_test_api_key', postData);
				const data = response.data;
				const isValid = true === response.success;
				// Render the status as plain text only. The message may contain
				// remote endpoint output, so colours are toggled via CSS classes
				// instead of inserting server-provided HTML.
				let message = '';
				if (typeof data === 'string') {
					message = data;
				} else if (data && typeof data.message === 'string') {
					message = data.message;
				}
				status.classList.remove('is-success', 'is-error');
				status.classList.add(isValid ? 'is-success' : 'is-error');
				status.textContent = `${isValid ? '✔' : '✖'} ${message}`;
			} catch {
				status.classList.remove('is-success', 'is-error');
				status.classList.add('is-error');
				status.textContent = `✖ ${__('A communication error has occurred.', 'fe-search-ai')}`;
			} finally {
				spinner.style.visibility = 'hidden';
			}
		});
	});

	// Delete Synced Data Button
	deleteButton?.addEventListener('click', async () => {
		if (
			// eslint-disable-next-line no-alert
			!confirm(fe_search_ai_sync_obj.i18n.confirm_delete_data)
		) {
			return;
		}
		deleteButton.disabled = true;
		const spinner = deleteButton.parentElement.querySelector('.spinner');
		spinner.style.visibility = 'visible';
		deleteStatus.textContent = '';
		try {
			const response = await wpPost('fe_search_ai_delete_vectors', {
				nonce: fe_search_ai_sync_obj.nonce,
			});
			if (response.success) {
				deleteStatus.style.color = 'green';
				deleteStatus.textContent = response.data;
				setTimeout(() => location.reload(), 1000);
			} else {
				throw new Error(response.data.message || 'Deletion failed.');
			}
		} catch (error) {
			deleteStatus.style.color = 'red';
			deleteStatus.textContent = __('A communication error has occurred.', 'fe-search-ai');
		} finally {
			deleteButton.disabled = false;
			spinner.style.visibility = 'hidden';
		}
	});

	// Delete Conversation Logs Button
	deleteConversationLogsButton?.addEventListener('click', async event => {
		event.preventDefault();
		event.stopPropagation();

		if (
			// eslint-disable-next-line no-alert
			!confirm(
				__(
					'Are you sure you want to delete all conversation logs? This action cannot be undone.',
					'fe-search-ai'
				)
			)
		) {
			return;
		}
		deleteConversationLogsButton.disabled = true;
		const spinner = deleteConversationLogsButton.parentElement.querySelector('.spinner');
		spinner.style.visibility = 'visible';
		deleteConversationLogsStatus.textContent = '';
		try {
			const response = await wpPost('fe_search_ai_delete_conversation_logs', {
				nonce: fe_search_ai_sync_obj.nonce,
			});
			if (response.success) {
				deleteConversationLogsStatus.style.color = 'green';
				deleteConversationLogsStatus.textContent = response.data;
			} else {
				throw new Error(response.data.message || 'Deletion failed.');
			}
		} catch (error) {
			deleteConversationLogsStatus.style.color = 'red';
			deleteConversationLogsStatus.textContent = __(
				'A communication error has occurred.',
				'fe-search-ai'
			);
		} finally {
			deleteConversationLogsButton.disabled = false;
			spinner.style.visibility = 'hidden';
		}
	});

	// Delete Operational Metrics Button
	deleteMetricsButton?.addEventListener('click', async event => {
		event.preventDefault();
		event.stopPropagation();

		if (
			// eslint-disable-next-line no-alert
			!confirm(
				__(
					'Are you sure you want to delete all operational metrics? This action cannot be undone.',
					'fe-search-ai'
				)
			)
		) {
			return;
		}
		deleteMetricsButton.disabled = true;
		const spinner = deleteMetricsButton.parentElement.querySelector('.spinner');
		spinner.style.visibility = 'visible';
		deleteMetricsStatus.textContent = '';
		try {
			const response = await wpPost('fe_search_ai_delete_interaction_metrics', {
				nonce: fe_search_ai_sync_obj.nonce,
			});
			if (response.success) {
				deleteMetricsStatus.style.color = 'green';
				deleteMetricsStatus.textContent = response.data;
			} else {
				throw new Error(response.data.message || 'Deletion failed.');
			}
		} catch (error) {
			deleteMetricsStatus.style.color = 'red';
			deleteMetricsStatus.textContent = __(
				'A communication error has occurred.',
				'fe-search-ai'
			);
		} finally {
			deleteMetricsButton.disabled = false;
			spinner.style.visibility = 'hidden';
		}
	});

	// Delete Evaluation Workflow Items Button
	deleteEvaluationItemsButton?.addEventListener('click', async event => {
		event.preventDefault();
		event.stopPropagation();

		if (
			// eslint-disable-next-line no-alert
			!confirm(
				__(
					'Are you sure you want to delete all evaluation workflow items? This action cannot be undone.',
					'fe-search-ai'
				)
			)
		) {
			return;
		}
		deleteEvaluationItemsButton.disabled = true;
		const spinner = deleteEvaluationItemsButton.parentElement.querySelector('.spinner');
		spinner.style.visibility = 'visible';
		deleteEvaluationItemsStatus.textContent = '';
		try {
			const response = await wpPost('fe_search_ai_delete_evaluation_items', {
				nonce: fe_search_ai_sync_obj.nonce,
			});
			if (response.success) {
				deleteEvaluationItemsStatus.style.color = 'green';
				deleteEvaluationItemsStatus.textContent = response.data;
			} else {
				throw new Error(response.data.message || 'Deletion failed.');
			}
		} catch (error) {
			deleteEvaluationItemsStatus.style.color = 'red';
			deleteEvaluationItemsStatus.textContent = __(
				'A communication error has occurred.',
				'fe-search-ai'
			);
		} finally {
			deleteEvaluationItemsButton.disabled = false;
			spinner.style.visibility = 'hidden';
		}
	});

	// Delete System Logs Button
	deleteLogsButton?.addEventListener('click', async () => {
		if (
			// eslint-disable-next-line no-alert
			!confirm(
				__(
					'Are you sure you want to delete all system logs? This action cannot be undone.',
					'fe-search-ai'
				)
			)
		) {
			return;
		}
		deleteLogsButton.disabled = true;
		const spinner = deleteLogsButton.parentElement.querySelector('.spinner');
		spinner.style.visibility = 'visible';
		deleteLogsStatus.textContent = '';
		try {
			const response = await wpPost('fe_search_ai_delete_system_logs', {
				nonce: fe_search_ai_sync_obj.nonce,
			});
			if (response.success) {
				deleteLogsStatus.style.color = 'green';
				deleteLogsStatus.textContent = response.data;
			} else {
				throw new Error(response.data.message || 'Deletion failed.');
			}
		} catch (error) {
			deleteLogsStatus.style.color = 'red';
			deleteLogsStatus.textContent = __(
				'A communication error has occurred.',
				'fe-search-ai'
			);
		} finally {
			deleteLogsButton.disabled = false;
			spinner.style.visibility = 'hidden';
		}
	});

	// Delete Retrieval Traces Button
	deleteTracesButton?.addEventListener('click', async () => {
		if (
			// eslint-disable-next-line no-alert
			!confirm(
				__(
					'Are you sure you want to delete all retrieval traces? This action cannot be undone.',
					'fe-search-ai'
				)
			)
		) {
			return;
		}
		deleteTracesButton.disabled = true;
		const spinner = deleteTracesButton.parentElement.querySelector('.spinner');
		spinner.style.visibility = 'visible';
		deleteTracesStatus.textContent = '';
		try {
			const response = await wpPost('fe_search_ai_delete_retrieval_traces', {
				nonce: fe_search_ai_sync_obj.nonce,
			});
			if (response.success) {
				deleteTracesStatus.style.color = 'green';
				deleteTracesStatus.textContent = response.data;
			} else {
				throw new Error(response.data.message || 'Deletion failed.');
			}
		} catch (error) {
			deleteTracesStatus.style.color = 'red';
			deleteTracesStatus.textContent = __(
				'A communication error has occurred.',
				'fe-search-ai'
			);
		} finally {
			deleteTracesButton.disabled = false;
			spinner.style.visibility = 'hidden';
		}
	});

	// "Change Model" Link Handler
	document.querySelectorAll('.fe-search-ai-change-model-link').forEach(link => {
		link.addEventListener('click', e => {
			e.preventDefault();
			const targetTabId = link.getAttribute('href');
			const targetTab = document.querySelector(
				`.nav-tab-wrapper a.nav-tab[href="${targetTabId}"]`
			);
			if (targetTab) {
				targetTab.click();
			}
		});
	});

	// Tab Link Handler (for in-page tab navigation links)
	document.querySelectorAll('.fe-search-ai-tab-link').forEach(link => {
		link.addEventListener('click', e => {
			e.preventDefault();
			const targetTabId = link.getAttribute('href');
			const targetTab = document.querySelector(
				`.nav-tab-wrapper a.nav-tab[href="${targetTabId}"]`
			);
			if (targetTab) {
				targetTab.click();
			}
		});
	});

	// --- Animation Speed Slider UI ---
	const animationSpeedSlider = document.querySelector('#fe_search_ai_animation_speed_slider');
	if (animationSpeedSlider) {
		const animationSpeedValue = document.querySelector('#fe_search_ai_animation_speed_value');

		animationSpeedSlider.addEventListener('input', () => {
			animationSpeedValue.textContent = animationSpeedSlider.value;
		});
	}

	// ==========================================================================
	// Accordion UI Logic (FINAL & COMPLETE VERSION)
	// ==========================================================================

	/**
	 * Initializes any open accordions within a specific container.
	 * This is the core function for making accordions visible.
	 *
	 * @param {HTMLElement} container - The element to search within.
	 * @param               textarea
	 */

	// --- CodeMirror Initialization ---

	// This function is now called specifically when its container becomes visible.
	function initializeCodeMirror(textarea) {
		if (!textarea || textarea.dataset.codemirrorInitialized) {
			return;
		}
		const isDisabled = textarea.dataset.disabled === 'true';
		const editor = CodeMirror.fromTextArea(textarea, {
			lineNumbers: true,
			mode: 'markdown',
			lineWrapping: true,
			readOnly: isDisabled,
		});
		if (isDisabled) {
			editor.getWrapperElement().style.backgroundColor = '#f0f0f0';
		}
		textarea.dataset.codemirrorInitialized = 'true';
		// Refresh is now handled by the tab/accordion logic.
	}

	// --- Accordion Click Handler (Event Delegation) ---

	// We listen on the entire settings page for clicks.
	const settingsWrapper = document.querySelector('.wrap');
	if (settingsWrapper) {
		// If there is any .accordion-content.open initially, show it and add a class to the title.
		settingsWrapper.querySelectorAll('.accordion-content.open').forEach(content => {
			content.style.display = 'block';
			const title = content.previousElementSibling;
			if (title && title.classList.contains('accordion-title')) {
				title.classList.add('is-open');
			}
		});

		settingsWrapper.addEventListener('click', e => {
			// Check if an accordion title was the target of the click.
			const title = e.target.closest('.accordion-title');
			if (!title) {
				return;
			}
			// If a checkbox inside the title was clicked, let it do its thing.
			if (e.target.tagName === 'INPUT' && e.target.type === 'checkbox') {
				return;
			}

			e.preventDefault();
			const content = title.nextElementSibling;
			if (content && content.classList.contains('accordion-content')) {
				// Simply toggle the display property. No animations, but always reliable.
				const isOpen = content.style.display === 'block';
				content.style.display = isOpen ? 'none' : 'block';
				// Update the open/closed state class on the title (used for the CSS arrow direction).
				if (isOpen) {
					title.classList.remove('is-open');
				} else {
					title.classList.add('is-open');
				}

				// If it was just opened, initialize any CodeMirror instances inside.
				if (!isOpen) {
					content.querySelectorAll('.fe-search-ai-prompt-editor').forEach(textarea => {
						initializeCodeMirror(textarea);
					});
					// Also explicitly refresh any that might already exist.
					content.querySelectorAll('.CodeMirror').forEach(cm => {
						if (cm.CodeMirror) {
							cm.CodeMirror.refresh();
						}
					});
				}
			}
		});
	}

	// --- Tab Navigation Logic ---

	if (tabsWrapper) {
		const tabContents = document.querySelectorAll('.tab-content');
		tabContents.forEach(content => (content.style.display = 'none'));

		const activateTab = targetId => {
			if (!targetId || !document.querySelector(targetId)) {
				return;
			}

			const targetTab = tabsWrapper.querySelector(`a[href = "${targetId}"]`);
			const targetContent = document.querySelector(targetId);

			tabsWrapper
				.querySelectorAll('.nav-tab')
				.forEach(tab => tab.classList.remove('nav-tab-active'));
			tabContents.forEach(content => (content.style.display = 'none'));

			if (targetTab && targetContent) {
				targetTab.classList.add('nav-tab-active');
				targetContent.style.display = 'block';

				// When a tab becomes visible, initialize any CodeMirror editors inside it.
				targetContent.querySelectorAll('.fe-search-ai-prompt-editor').forEach(textarea => {
					initializeCodeMirror(textarea);
				});
			}

			// Remember the last active tab so that it can be restored after saving settings.
			try {
				window.localStorage.setItem('fe_search_ai_active_tab', targetId);
			} catch (e) {
				// Silently ignore storage errors.
			}

			if (history.pushState) {
				history.pushState(null, '', targetId);
			} else {
				location.hash = targetId;
			}
		};

		tabsWrapper.addEventListener('click', e => {
			if (e.target.classList.contains('nav-tab')) {
				e.preventDefault();
				activateTab(e.target.getAttribute('href'));
			}
		});

		// On initial page load, activate the correct tab.
		setTimeout(() => {
			const hash = window.location.hash;
			const initialTabAnchor = hash ? tabsWrapper.querySelector(`a[href = "${hash}"]`) : null;
			let initialTabId = null;
			if (hash && initialTabAnchor) {
				// 1) If the URL hash is valid, prefer it.
				initialTabId = hash;
			} else {
				// 2) If there is no hash, try the tab ID stored in localStorage.
				let storedTabId = null;
				try {
					storedTabId = window.localStorage.getItem('fe_search_ai_active_tab');
				} catch (e) {
					storedTabId = null;
				}
				if (storedTabId && tabsWrapper.querySelector(`a[href = "${storedTabId}"]`)) {
					initialTabId = storedTabId;
				} else {
					// 3) If neither is available, fall back to the first tab.
					initialTabId = tabsWrapper.querySelector('.nav-tab')?.getAttribute('href');
				}
			}
			if (initialTabId) {
				activateTab(initialTabId);
			}
		}, 50);
	}

	// ==========================================================================
	// License Activation & Deactivation
	// ==========================================================================

	// License key visibility toggle (Show/Hide password).
	const licenseInput = document.getElementById('fe_search_ai_license_key_input');
	const licenseToggle = document.getElementById('fe_search_ai_license_toggle_visibility');
	if (licenseInput && licenseToggle) {
		licenseToggle.addEventListener('click', () => {
			const isPassword = licenseInput.type === 'password';
			licenseInput.type = isPassword ? 'text' : 'password';
			licenseToggle.textContent = isPassword
				? __('Hide', 'fe-search-ai')
				: __('Show', 'fe-search-ai');
		});
	}

	// We must use event delegation on the document body, because the license tab
	// is part of the main settings form, not a separate Pro feature.
	document.body.addEventListener('click', async e => {
		let action = '';
		let button = null;
		if (e.target.id === 'fe_search_ai_license_activate') {
			action = 'activate';
			button = e.target;
		} else if (e.target.id === 'fe_search_ai_license_deactivate') {
			action = 'deactivate';
			button = e.target;
		}

		// If a license button was not clicked, do nothing.
		if (!button) {
			return;
		}

		const licenseKeyInput = document.getElementById('fe_search_ai_license_key_input');
		const licenseKey = licenseKeyInput ? licenseKeyInput.value : '';
		const spinner = button.parentElement.querySelector('.spinner');
		button.disabled = true;
		spinner.style.visibility = 'visible';
		try {
			// Use the wpPost helper function we already defined.
			const response = await wpPost('fe_search_ai_manage_license', {
				nonce: fe_search_ai_sync_obj.nonce,
				license_key: licenseKey,
				license_action: action,
			});

			if (!response.success) {
				// Throw an error so that the catch block can show the backend message.
				throw new Error(response.data?.message || 'License operation failed.');
			}

			// Always reload the page to show the new status.
			location.reload();
		} catch (error) {
			// eslint-disable-next-line no-alert
			alert(
				error.message ||
					__('An error occurred during activation. Please try again.', 'fe-search-ai')
			);
			button.disabled = false;
			spinner.style.visibility = 'hidden';
		}
	});

	if (document.body.classList.contains('toplevel_page_fe-search-ai')) {
		const wrap = document.querySelector('.wrap');
		const header = document.querySelector('#plugin_header');
		const firstNotice = document.querySelector('.notice.settings-error');

		if (wrap && header && firstNotice) {
			wrap.insertBefore(firstNotice, header);
		}

		// Taxonomy configuration toggle functionality
		document.addEventListener('change', function (event) {
			if (event.target.matches('input[name*="[snippet_taxonomies]"][name*="[enabled]"]')) {
				const checkbox = event.target;
				const wrapperClass = checkbox.dataset.targetWrapperClass;
				const scope = checkbox.closest('td') || checkbox.closest('tr') || document;
				const wrapper = wrapperClass
					? scope.querySelector(`.${wrapperClass}`)
					: scope.querySelector('.fe-search-ai-tax-config-wrapper');
				if (!wrapper) {
					return;
				}
				wrapper.style.display = checkbox.checked ? 'block' : 'none';
			}
		});
	}
});
