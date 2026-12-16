/* DeCS field for OPS 3.5. Uses the native controlled vocabulary renderer. */
(function () {
    'use strict';

    const registry = window.pkp && window.pkp.registry;
    const base = registry && registry.getComponent('PkpFieldControlledVocab');
    if (!base) {
        console.error('[decsKeywords] Componente nativo indisponível ao carregar o plugin.');
        return;
    }

    // Requests and timers belong to each field instance and each language.
    const states = new WeakMap();

    /**
     * Returns the request and interface state of a field, creating it on first use.
     *
     * @param {Object} field the field component instance
     * @return {Object} the mutable state of the field
     */
    const stateOf = (field) => {
        if (!states.has(field)) {
            states.set(field, {
                id: 0, timer: null, xhr: null, resultQuery: null, resultLocale: null, disposed: false,
                pendingEnter: null, navigated: false, root: null, onKeydown: null, onMousemove: null, notice: null,
            });
        }
        return states.get(field);
    };

    /**
     * Returns the name of a keyword value.
     *
     * @param {string|Object} value a keyword name or an object with a {@code name} property
     * @return {string} the name, or an empty string if there is none
     */
    const nameOf = (value) => typeof value === 'string' ? value : (value && value.name) || '';

    /**
     * Normalizes a keyword name for case-insensitive comparison.
     *
     * @param {string|Object} value a keyword name or an object with a {@code name} property
     * @return {string} the trimmed, NFC-normalized, lower-case name
     */
    const normalize = (value) => nameOf(value).trim().normalize('NFC').toLocaleLowerCase();

    /**
     * Returns the locale used to query DeCS for a field.
     *
     * @param {Object} field the field component instance
     * @return {string} the active locale, or an empty string for a single-language field
     */
    const localeOf = (field) => field.isMultilingual ? field.localeKey : '';

    const NAVIGATION_KEYS = new Set(['ArrowDown', 'ArrowUp', 'Home', 'End', 'PageUp', 'PageDown']);
    const MIN_QUERY_LENGTH = 3;

    /**
     * Tells whether a text has enough letters and digits to query DeCS.
     *
     * @param {string} query the typed text
     * @return {boolean} true if it has at least {@code MIN_QUERY_LENGTH} letters and digits
     */
    const isLongEnough = (query) => (query.match(/[\p{L}\p{N}]/gu) || []).length >= MIN_QUERY_LENGTH;

    /**
     * Tells whether the loaded suggestions belong to the current text and locale.
     *
     * @param {Object} field the field component instance
     * @param {Object} state the state of the field
     * @return {boolean} true if the suggestions match the current query
     */
    const hasCurrentResults = (field, state) => state.resultQuery !== null
        && state.resultQuery === (field.inputValue || '').trim() && state.resultLocale === localeOf(field);

    /**
     * Shows a message below the field, creating the message element on first use.
     *
     * <p>The element is announced by screen readers. Does nothing before the
     * field is mounted or after it is unmounted.</p>
     *
     * @param {Object} field the field component instance
     * @param {string} message the text to show
     */
    function showNotice(field, message) {
        const state = stateOf(field);
        if (!state.root || state.disposed) return;
        if (!state.notice) {
            state.notice = document.createElement('p');
            state.notice.className = 'decsKeywords__notice';
            state.notice.setAttribute('role', 'status');
            state.notice.setAttribute('aria-live', 'polite');
            state.notice.style.cssText = 'margin:0.25rem 0 0;font-size:0.875rem;color:#d00a0a;';
        }
        state.notice.textContent = message;
        if (!state.notice.isConnected) state.root.appendChild(state.notice);
    }

    /**
     * Removes the message shown below the field, if any.
     *
     * @param {Object} field the field component instance
     */
    function hideNotice(field) {
        const notice = stateOf(field).notice;
        if (notice) notice.remove();
    }

    /**
     * Discards all pending work and loaded suggestions of a field.
     *
     * <p>Cancels the debounce timer and the running request, clears the
     * suggestions and any pending Enter, and increments the request ID so
     * that late responses are ignored.</p>
     *
     * @param {Object} field the field component instance
     * @return {Object} the state of the field
     */
    function invalidate(field) {
        const state = stateOf(field);
        state.id += 1;
        clearTimeout(state.timer);
        state.timer = null;
        const xhr = state.xhr;
        state.xhr = null;
        if (xhr) xhr.abort();
        state.resultQuery = null;
        state.resultLocale = null;
        state.pendingEnter = null;
        state.navigated = false;
        field.suggestions = [];
        field.allSuggestions = [];
        field.suggestionsLoading = false;
        return state;
    }

    const component = {
        ...base,
        name: 'FieldDecsKeywords',
        props: {
            ...base.props,
            allowCustom: {type: Boolean, default: false},
        },
        methods: {
            ...base.methods,

            /**
             * Schedules a DeCS query for the current text.
             *
             * <p>Called by the native component whenever the text changes.
             * Discards previous suggestions and queries DeCS after 500 ms
             * without typing, once the text has {@code MIN_QUERY_LENGTH}
             * letters and digits.</p>
             */
            getSuggestions() {
                const state = invalidate(this);
                hideNotice(this);
                const query = (this.inputValue || '').trim();
                if (!isLongEnough(query) || state.disposed) return;
                const id = state.id;
                const locale = localeOf(this);
                state.timer = setTimeout(() => {
                    state.timer = null;
                    if (id !== state.id || state.disposed) return;
                    this.decsRequest(query, locale, id);
                }, 500);
            },

            /**
             * Requests DeCS suggestions from the OPS vocabulary API.
             *
             * <p>Responses for another text, locale or request ID are ignored.
             * Duplicate names are removed. When an Enter is pending, it is
             * resolved with the new suggestions.</p>
             *
             * @param {string} query the text to search for
             * @param {string} locale the field locale, or an empty string
             * @param {number} id the request ID taken from the field state
             */
            decsRequest(query, locale, id) {
                const state = stateOf(this);
                const isCurrent = () => !state.disposed && id === state.id
                    && query === (this.inputValue || '').trim() && locale === localeOf(this);
                this.suggestionsLoading = true;
                state.xhr = window.jQuery.ajax({
                    url: this.apiUrl,
                    type: 'GET',
                    data: {term: query, ...(this.isMultilingual ? {locale} : {})},
                    success: (data) => {
                        if (!isCurrent()) return;
                        const seen = new Set();
                        this.allSuggestions = (Array.isArray(data) ? data : [])
                            .filter((entry) => {
                                const key = normalize(entry);
                                if (!key || seen.has(key)) return false;
                                seen.add(key);
                                return true;
                            })
                            .map((entry) => {
                                const {name, label = null, identifier = null, ...extraItems} = entry;
                                return {value: entry, label: label === null ? name : label};
                            });
                        state.resultQuery = query;
                        state.resultLocale = locale;
                        this.setSuggestions();
                        if (state.pendingEnter) {
                            const {input} = state.pendingEnter;
                            state.pendingEnter = null;
                            this.resolveEnter(input);
                        }
                    },
                    error: (xhr, status) => {
                        if (!isCurrent() || status === 'abort') return;
                        state.pendingEnter = null;
                        this.suggestions = [];
                        this.allSuggestions = [];
                        this.ajaxErrorCallback(xhr);
                    },
                    complete: () => {
                        if (!isCurrent()) return;
                        this.suggestionsLoading = false;
                        state.xhr = null;
                    },
                });
            },

            /**
             * Schedules a DeCS query for the current text.
             *
             * <p>Retained for compatibility with native callers; it replaces
             * the native debounced loader.</p>
             */
            loadSuggestions() {
                this.getSuggestions();
            },

            /**
             * Shows the loaded suggestions that are not selected yet.
             *
             * <p>Shows nothing if the suggestions belong to another text or
             * locale. The DeCS service can match synonyms, so results are not
             * filtered by requiring the query to occur inside the preferred
             * label.</p>
             */
            setSuggestions() {
                const state = stateOf(this);
                if (state.resultQuery !== (this.inputValue || '').trim()
                    || state.resultLocale !== localeOf(this)) {
                    this.suggestions = [];
                    return;
                }
                const selected = new Set((this.currentSelected || []).map((entry) => normalize(entry.value)));
                this.suggestions = this.allSuggestions.filter((entry) => !selected.has(normalize(entry.value)));
            },

            /**
             * Selects a suggestion chosen in the native combobox.
             *
             * <p>Unlike the native method, an empty choice never turns the typed
             * text into a free keyword.</p>
             *
             * @param {?Object} suggestion the chosen suggestion, or null
             */
            selectSuggestion(suggestion) {
                if (suggestion) this.select(suggestion);
            },

            /**
             * Adds a suggestion to the selected keywords and clears the text.
             *
             * <p>Only suggestions returned for the current text and locale are
             * accepted. Names already selected are ignored, without
             * distinguishing upper and lower case.</p>
             *
             * @param {Object} suggestion the suggestion to add
             */
            select(suggestion) {
                const state = stateOf(this);
                if (!suggestion || state.resultQuery !== (this.inputValue || '').trim()
                    || state.resultLocale !== localeOf(this)) return;
                const candidate = this.allSuggestions.find((entry) => entry === suggestion
                    || JSON.stringify(entry.value) === JSON.stringify(suggestion.value));
                if (!candidate) return;
                const selected = this.currentSelected || [];
                if (selected.some((entry) => normalize(entry.value) === normalize(candidate.value))) return;
                this.setSelected([...selected, candidate]);
                this.inputValue = '';
                invalidate(this);
            },

            /**
             * Handles keys pressed in the field input before the native combobox.
             *
             * <p>The native Headless UI combobox handles Enter without an active
             * option by closing itself, which empties the input box while
             * inputValue keeps the text. It also activates the first option
             * automatically, so Enter would pick it instead of the typed term.
             * This method takes over Enter unless the user highlighted an
             * option with the arrow keys or the mouse. If the suggestions are
             * not loaded yet, the DeCS query runs immediately and Enter is
             * resolved when the response arrives.</p>
             *
             * @param {KeyboardEvent} event the keydown event, in the capture phase
             */
            handleKeydown(event) {
                if (event.target.tagName !== 'INPUT' || event.isComposing) return;
                const state = stateOf(this);
                if (NAVIGATION_KEYS.has(event.key)) {
                    state.navigated = true;
                    return;
                }
                if (event.key !== 'Enter') return;
                const query = (this.inputValue || '').trim();
                if (!query || state.disposed) return;
                // An option chosen with the arrow keys or the mouse keeps the native behaviour.
                const activeId = event.target.getAttribute('aria-activedescendant');
                if (state.navigated && activeId && document.getElementById(activeId)
                    && hasCurrentResults(this, state)) return;
                event.preventDefault();
                event.stopPropagation();
                if (!isLongEnough(query)) {
                    showNotice(this, `Digite pelo menos ${MIN_QUERY_LENGTH} letras para buscar descritores DeCS.`);
                    return;
                }
                if (hasCurrentResults(this, state)) {
                    this.resolveEnter(event.target);
                    return;
                }
                if (state.pendingEnter) return;
                state.pendingEnter = {input: event.target};
                if (state.timer) {
                    clearTimeout(state.timer);
                    state.timer = null;
                    this.decsRequest(query, localeOf(this), state.id);
                }
            },

            /**
             * Selects the descriptor that matches the typed text after Enter.
             *
             * <p>Selects only a descriptor returned by DeCS for the current
             * query: an exact name match or, failing that, the only result (a
             * synonym match). Otherwise, or if the descriptor is already
             * selected, keeps the text and shows a message below the field.</p>
             *
             * @param {?HTMLInputElement} input the field input, cleared after a selection
             */
            resolveEnter(input) {
                const state = stateOf(this);
                if (!hasCurrentResults(this, state)) return;
                const query = (this.inputValue || '').trim();
                const key = normalize(query);
                const exact = this.allSuggestions.filter((entry) => normalize(entry.value) === key);
                const candidate = exact.length === 1 ? exact[0]
                    : (this.allSuggestions.length === 1 ? this.allSuggestions[0] : null);
                if (candidate) {
                    const isSelected = (this.currentSelected || [])
                        .some((entry) => normalize(entry.value) === normalize(candidate.value));
                    if (isSelected) {
                        showNotice(this, `O descritor "${nameOf(candidate.value)}" já está selecionado.`);
                        return;
                    }
                    this.select(candidate);
                    // The combobox input is not bound to inputValue; clear the box too.
                    if (input && !(this.inputValue || '').trim()) input.value = '';
                    return;
                }
                showNotice(this, this.allSuggestions.length
                    ? 'Selecione um descritor DeCS na lista de sugestões.'
                    : `Nenhum descritor DeCS encontrado para "${query}".`);
            },
        },

        /**
         * Installs the keyboard and mouse listeners on the field root element.
         *
         * <p>The listeners use the capture phase so that they run before the
         * native input handlers. A mouse move over an option counts as
         * navigation, like the arrow keys.</p>
         */
        mounted() {
            if (typeof base.mounted === 'function') base.mounted.call(this);
            const state = stateOf(this);
            const root = this.$el && this.$el.nodeType === Node.ELEMENT_NODE ? this.$el : null;
            if (!root) {
                console.error('[decsKeywords] Elemento raiz do campo indisponível; Enter usa o comportamento nativo.');
                return;
            }
            state.root = root;
            state.onKeydown = (event) => this.handleKeydown(event);
            state.onMousemove = (event) => {
                if (event.target.closest && event.target.closest('.autosuggest__results-item')) state.navigated = true;
            };
            root.addEventListener('keydown', state.onKeydown, true);
            root.addEventListener('mousemove', state.onMousemove, true);
        },
        watch: {
            ...base.watch,

            /**
             * Ignores changes of the field value.
             *
             * <p>Selection is supplied by the native form. The native watcher
             * would reload the vocabulary and replace selected values using
             * object identity.</p>
             */
            value() {},

            /**
             * Queries DeCS again when the user switches the field language.
             */
            localeKey() {
                this.getSuggestions();
            },
        },

        /**
         * Cancels pending work and removes the listeners and the message
         * before the field is destroyed.
         */
        beforeUnmount() {
            const state = invalidate(this);
            state.disposed = true;
            if (state.root) {
                state.root.removeEventListener('keydown', state.onKeydown, true);
                state.root.removeEventListener('mousemove', state.onMousemove, true);
            }
            hideNotice(this);
            state.root = null;
            state.onKeydown = null;
            state.onMousemove = null;
            if (typeof base.beforeUnmount === 'function') base.beforeUnmount.call(this);
        },
    };

    registry.registerComponent('field-decs-keywords', component);
    registry.registerComponent('FieldDecsKeywords', component);
})();
