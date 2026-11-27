/*
 * This file is part of POOL (PHP Object-Oriented Library)
 *
 * (c) Alexander Manhart <alexander@manhart-it.de>
 *
 * For a list of contributors, please see the CONTRIBUTORS.md file
 * @see https://github.com/manhart/pool/blob/master/CONTRIBUTORS.md
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code, or visit the following link:
 * @see https://github.com/manhart/pool/blob/master/LICENSE
 *
 * For more information about this project:
 * @see https://github.com/manhart/pool
 */

class GUI_Module
{
    /** @var {string} name contains the unique name of the module */
    name = '';
    /** @var {string} moduleSelector contains the ID selector for the HTML Element of the module */
    moduleSelector = '';
    className = this.constructor.name;
    /** @var {string} fullyQualifiedClassName of the php module - is required by Ajax Calls */
    fullyQualifiedClassName = this.constructor.name;
    #parent = null;
    /** property contains the html element of the module */
    #rootElement = null;

    /**
     * @param {string} name unique name of the module
     */
    constructor(name)
    {
        this.name = name;
        this.moduleSelector = `#${name}`;
        // 10.02.2022, AM, sometimes the edge has an undefined className (especially when we put new versions live)
        if (typeof this.className == 'undefined') {
            if (!window['pool_GUI_Module_unknown_className']) {
                alert('An unknown error has occurred in your browser. Please try to clear the browser cache. Key combination is: ' +
                    'Ctrl+Shift+Del. ' + String.fromCharCode(10) + 'If this does not help, contact our IT (software developers).');
            }
            window['pool_GUI_Module_unknown_className'] = 1;
        }

        Weblication.getInstance().registerModule(this);
    }

    /**
     * Destroys the current module by unregistering it from the Weblication instance.
     *
     * @return {void}
     */
    destroy()
    {
        Weblication.getInstance().unregisterModule(this);
    }

    /**
     * Marks the root element as a pool module
     */
    markAsPoolModule()
    {
        if(!this.getRootElement()) {
            return;
        }
        this.#rootElement.poolModule = this;
        this.#rootElement.classList.add('pool-module');
        this.#rootElement.setAttribute('data-pool-class-name', this.constructor.name);
    }

    /**
     * Initializes the module
     *
     * @param {object} options - options passed to the module
     */
    init(options = {})
    {
    }

    /**
     * Returns the name of the module
     *
     * @returns {string}
     */
    getName()
    {
        return this.name;
    }

    /**
     * Returns the className of the module
     *
     * @returns {string}
     */
    getClassName()
    {
        return this.className;
    }

    /**
     * Sets the fully qualified className of the php module
     *
     * @param {string} fullyQualifiedClassName
     */
    setFullyQualifiedClassName(fullyQualifiedClassName)
    {
        this.fullyQualifiedClassName = fullyQualifiedClassName;
        return this;
    }

    /**
     * Returns the fully qualified className of the php module
     * @see https://www.php.net/manual/en/language.namespaces.rules.php
     * @returns {string}
     */
    getFullyQualifiedClassName()
    {
        return this.fullyQualifiedClassName;
    }

    /**
     * populates named Elements with the data of an iterator
     * @see FormData.entries()
     * @param {Iterable} data key is used as name value may be an array in which case the function will attempt to find elements named `name[]` analog to the way php parses a
     *     form. <br> Currently only supports one layer of nesting
     * @param {Element} node the Element in which to search, typically a specific form or fieldset
     * @param overwriteDefault additionally write the value to the defaultValue
     * @param {function(number, number)} indexMapper is given the current iteration counter (0 based) and the length of the provided data array. The function is expected to return
     *     an appropriate index
     */
    loadFormData(data, node, overwriteDefault = false, indexMapper = x => x) {
        for (const [name, dataItem] of data) {
            const htmlName = (isArray(dataItem) || isObject(dataItem)) ? name + '[]' : name;
            const dataFields = node.querySelectorAll(`[name='${htmlName}']`);
            dataFields.forEach((dataField, index) => {
                let newValue;
                if (isArray(dataItem)) newValue = dataItem[indexMapper(index, dataItem.length)];
                else if (isObject(dataItem)) {
                    if (dataItem.hasOwnProperty(index)) newValue = dataItem[index];
                    else return;
                }
                else newValue = dataItem;
                queueMicrotask(this.loadFormValue.bind(this, newValue, dataField, overwriteDefault));
            });
        }
    }

    /**
     * Loads a value into the HTML input/select
     * @param value new value to assign
     * @param {Element<input>} input the input element
     * @param overwriteDefault additionally write the value to the defaultValue
     */
    loadFormValue(value, input, overwriteDefault = false)
    {
        const isCheckbox = input.type === 'checkbox';
        const isRadio = input.type === 'radio';
        const isSelect = (input.tagName.toLowerCase() === 'select');
        let changed;
        if (isCheckbox) {
            changed = input.checked !== value || (overwriteDefault && input.defaultChecked !== value);
            input.checked = value;
            if (overwriteDefault) input.defaultChecked = input.checked;
        } else if (isRadio) {
            const wasChecked = input.checked;
            const checked = input.checked = input.value === value;
            if (overwriteDefault) input.defaultChecked = checked;
            changed = checked > wasChecked;//as per HTML spec only on rise
        }
        else if(isSelect) {
            //select-one compatible @todo multiple
            // for <select>, the default state is defined by option.defaultSelected, not by select.defaultValue
            const prevValue = input.value;
            changed = prevValue !== value;
            input.value = value;
            if(overwriteDefault) {
                // optional / legacy: input.defaultValue = input.value;
                for(const opt of input.options) {
                    if(opt.defaultSelected !== opt.selected) changed = true;
                    opt.defaultSelected = opt.selected
                }
            }
        }
        else {
            changed = input.value !== value || (overwriteDefault && input.defaultValue !== value);
            input.value = value;
            if (overwriteDefault) input.defaultValue = input.value;//in case you missed the memo, JS is strange so only .value will normalize assigned data
        }
        if (changed) {
            const detail = {source: 'loadFormValue', overwriteDefault};
            input.dispatchEvent(new CustomEvent('change', {bubbles: true, detail}));
        }
    }

    /**
     * @param {HTMLFormElement} form
     * @returns {boolean}
     */
    isFormDirty(form)
    {
        const fields = form.querySelectorAll('input, select, textarea');

        for(const el of fields) {
            if(el.disabled || el.readOnly || !el.name) continue;

            const type = (el.type || '').toLowerCase();
            const tag = el.tagName.toLowerCase();

            if(type === 'checkbox' || type === 'radio') {
                if(el.checked !== el.defaultChecked) {
                    return true;
                }
                continue;
            }

            if(tag === 'select') {
                // select-multiple: compare per option
                if(el.multiple) {
                    for(const opt of el.options) {
                        if(opt.selected !== opt.defaultSelected) return true;
                    }
                    continue;
                }

                // With no default selection, keep -1 so selecting the first option counts as a change.
                let defaultIndex = -1;
                for(let i = 0; i < el.options.length; i++) {
                    if(el.options[i].defaultSelected) {
                        defaultIndex = i;
                        break; // first defaultSelected wins
                    }
                }

                if(el.selectedIndex !== defaultIndex) {
                    return true;
                }
                continue;
            }

            // text/number/etc.
            if(el.value !== el.defaultValue) {
                return true;
            }
        }
        return false;
    }

    setControlDefault(control, value, {
        setCurrent = true,
        writeLegacyDataset = false,
    } = {})
    {
        const tag = control.tagName.toLowerCase();
        const type = (control.type || "").toLowerCase();

        // Prevents an old data-empty-default-value from "destroying" our defaults later
        if(control.hasAttribute?.("data-empty-default-value")) {
            control.removeAttribute("data-empty-default-value");
        }

        if(type === 'checkbox') {
            const v = !!value;
            control.defaultChecked = v;
            if(setCurrent) control.checked = v;
            if(writeLegacyDataset) this.setLegacyDatasetDefaults(control, v);
            return;
        }

        if(type === 'radio') {
            if(value == null) {
                control.defaultChecked = false;
                if(setCurrent) control.checked = false;
                if(writeLegacyDataset) this.setLegacyDatasetDefaults(control, false);
                return;
            }
            const shouldBeChecked = control.value === String(value);
            control.defaultChecked = shouldBeChecked;
            if(setCurrent) control.checked = shouldBeChecked;
            if(writeLegacyDataset) this.setLegacyDatasetDefaults(control, shouldBeChecked);
            return;
        }

        if(tag === 'select') {
            const isMultiple = !!control.multiple;

            // null/undefined semantics:
            // - select-one: "no default" -> everything false
            // - select-multiple: empty set
            if(value == null) {
                for(const opt of control.options) {
                    opt.defaultSelected = false;
                    if(setCurrent) opt.selected = false;
                }
                if(writeLegacyDataset) this.setLegacyDatasetDefaults(control, null);

                if(setCurrent && control.classList?.contains("selectpicker") && typeof jQuery !== "undefined") {
                    jQuery(control).selectpicker("refresh");
                }
                return;
            }

            const wanted = isMultiple
                ? new Set((Array.isArray(value) ? value : (value == null ? [] : [value])).map(String))
                : new Set([String(value)]);

            for(const opt of control.options) {
                const on = wanted.has(opt.value);
                opt.defaultSelected = on;
                if(setCurrent) opt.selected = on;
            }

            if(writeLegacyDataset) {
                if(isMultiple) this.setLegacyDatasetDefaults(control, Array.from(wanted));
                else this.setLegacyDatasetDefaults(control, value);
            }

            // selectpicker support (as in clearControls)
            if(setCurrent && control.classList?.contains("selectpicker") && typeof jQuery !== "undefined") {
                jQuery(control).selectpicker("refresh");
            }
            return;
        }

        // input/textarea defaultValue
        const v = value ?? "";
        control.defaultValue = String(v);
        if(setCurrent) control.value = control.defaultValue;
        if(writeLegacyDataset) this.setLegacyDatasetDefaults(control, control.defaultValue);
    }

    setLegacyDatasetDefaults(control, value)
    {
        const tag = control.tagName.toUpperCase();
        const type = (control.type || "").toUpperCase();

        // SPAN: clearControls uses data-default-value and sets innerHTML
        if(tag === "SPAN") {
            if(value === null || value === undefined) control.removeAttribute("data-default-value");
            else control.setAttribute("data-default-value", String(value));
            return;
        }

        // Checkbox/Radio: clearControls uses data-default-checked + elem.dataset.defaultChecked (string2bool)
        if(type === "CHECKBOX" || type === "RADIO") {
            control.setAttribute("data-default-checked", normalizeBool(value).toString()); // "true"/"false"
            return;
        }

        // Select: clearControls uses data-default-value and sets elem.value
        if(type === "SELECT-ONE") {
            if(value === null || value === undefined) control.removeAttribute("data-default-value");
            else control.setAttribute("data-default-value", String(value));
            return;
        }

        // SELECT-MULTIPLE: clearControls uses data-default-value and sets elem.value if select-one
        if(type === "SELECT-MULTIPLE") {
            const arr = Array.isArray(value) ? value : (value == null ? [] : [value]);
            control.setAttribute("data-default-value", JSON.stringify(arr.map(String))); // für gepatchtes clearControls
            return;
        }

        // All other inputs/textareas: clearControls uses data-default-value
        if(value === null || value === undefined) control.removeAttribute("data-default-value");
        else control.setAttribute("data-default-value", String(value));
    }

    /**
     * Applies initial/default values to form controls and (optionally) mirrors them into legacy
     * `data-default-*` attributes for backward compatibility with older `clearControls()` logic.
     *
     * The `initialValues` object maps field names to values. For array/object values, the function
     * targets fields named `name[]` (PHP-style) and distributes values by index.
     *
     * Supported mapping rules:
     * - Primitive (string/number/bool/null): applied to all matching fields by name.
     * - Array: values are distributed by index (optionally remapped via `indexMapper`).
     * - Object (index -> value): values are applied only for existing numeric indices.
     *
     * Default state behavior:
     * - Text inputs / textarea: sets `defaultValue` (and optionally `value`)
     * - Checkbox: sets `defaultChecked` (and optionally `checked`)
     * - Radio: sets `defaultChecked` based on matching `value` (and optionally `checked`)
     * - Select: sets `option.defaultSelected` (and optionally `option.selected`)
     *
     * Backward compatibility:
     * If `writeLegacyDataset` is true, also writes legacy attributes used by older code:
     * - `data-default-value` for text/select/span
     * - `data-default-checked` for checkbox/radio
     * - For SELECT-MULTIPLE, `data-default-value` is written as a JSON array string
     *   (e.g. '["A","B"]') to support patched legacy reset code.
     *
     * Notes:
     * - Controls must exist in the DOM when this runs (otherwise nothing will be found).
     * - This function intentionally does not dispatch change/input events.
     *
     * @param {Object<string, any>} initialValues
     *   Mapping of control names to initial values. Arrays/objects imply `name[]` fields.
     * @param {ParentNode} rootNode
     *   DOM node within which controls are searched (typically a <form> or <fieldset>).
     * @param {Object} [opts]
     * @param {boolean} [opts.setCurrent=true]
     *   If true, sets the current UI state to match the defaults (value/checked/selected).
     * @param {(index:number, length:number)=>number} [opts.indexMapper=(x)=>x]
     *   Remaps indices when distributing array values across multiple `name[]` controls.
     * @param {boolean} [opts.writeLegacyDataset=false]
     *   If true, mirrors defaults into legacy `data-default-*` attributes.
     * @returns {void}
     */
    applyInitialDefaults(initialValues, rootNode, {setCurrent = true, writeLegacyDataset = false, indexMapper = x => x} = {})
    {
        for(const [name, dataItem] of Object.entries(initialValues ?? {})) {
            const isArr = Array.isArray(dataItem);
            const isObj = dataItem !== null && typeof dataItem === "object" && !isArr;

            const htmlName = (isArr || isObj) ? `${name}[]` : name;
            const selector = `[name="${htmlName}"]`;
            const fields = rootNode.querySelectorAll(selector);

            fields.forEach((field, index) => {
                let v;

                if(isArr) v = dataItem[indexMapper(index, dataItem.length)];
                else if(isObj) {
                    if(!Object.prototype.hasOwnProperty.call(dataItem, index)) return;
                    v = dataItem[index];
                }
                else v = dataItem;

                this.setControlDefault(field, v, {setCurrent, writeLegacyDataset});
            });
        }
    }

    /**
     * Extracts the current logical form state from the DOM.
     *
     * Differences to FormData:
     *  - includes unchecked checkboxes as false
     *  - includes unselected radio groups as null
     *  - preserves name[] ordering
     *  - optionally includes <input type="hidden">
     *
     * @param {HTMLFormElement} form
     * @param {Object} [opts]
     * @param {boolean} [opts.includeHidden=false]
     * @returns {Object<string, any>}
     */
    getCurrentFormValues(form, opts = {})
    {
        const {
            includeHidden = false
        } = opts;

        const values = {};
        const fields = form.querySelectorAll('input, select, textarea');

        const radioSeen = new Set();

        for(const el of fields) {
            if(el.disabled || !el.name) continue;

            const type = (el.type || '').toLowerCase();
            const tag = el.tagName.toLowerCase();
            const name = el.name;

            if(type === 'hidden' && !includeHidden) {
                continue;
            }

            // PHP-style name[]
            if(name.endsWith('[]')) {
                const base = name.slice(0, -2);
                values[base] ??= [];
                if(type === 'checkbox') {
                    values[base].push(!!el.checked);
                }
                else {
                    values[base].push(el.value);
                }
                continue;
            }

            if(type === 'checkbox') {
                values[name] = !!el.checked;
                continue;
            }

            if(type === 'radio') {
                if(radioSeen.has(name)) continue;
                radioSeen.add(name);
                const checked = form.querySelector(`input[type="radio"][name="${CSS.escape(name)}"]:checked`);
                values[name] = checked ? checked.value : null;
                continue;
            }

            if(tag === 'select' && el.multiple) {
                values[name] = Array.from(el.selectedOptions).map(o => o.value);
                continue;
            }

            values[name] = el.value;
        }

        return values;
    }


    /**
     * parses the response as JSON
     * @param {Response} response
     * @returns {Promise<*>}
     */
    async parseJSON(response)
    {
        let json;
        let text = await response.text();
        try {
            json = JSON.parse(text);
        } catch (e) {
            throw new PoolAjaxResponseError('Invalid server response: \n' + text, e);
        }
        return json;
    }

    /**
     * promise-based ajax request to server-side GUI-Modul<br>
     * Formats the Parameters and calls the fetch-API
     * @see https://developer.mozilla.org/en-US/docs/Web/API/fetch
     * @see https://developer.mozilla.org/en-US/docs/Web/API/Fetch_API/Using_Fetch
     * @see https://blog.openreplay.com/ajax-battle-xmlhttprequest-vs-the-fetch-api
     * @param {string} ajaxMethod Alias name of the method to call
     * @param {object|FormData} data Object containing parameters passed to server method
     * @param {object} options Request options e.g. {method:'POST'}
     * @returns {Promise<*>} Resolves to the value returned by the method or rejects with an error thrown by the method
     */
    request(ajaxMethod, data = {}, options = {})
    {
        if((options === null || typeof options !== 'object')) {
            options = {};
        }
        // the data attribute is a simplification for parameter passing. POST => body = data. GET => query = data.
        let key;
        switch(options.method ??= 'POST') {
            case 'GET':
                key = 'query';
                break;
            case 'POST':
                key = 'body';
                break;
            default:
                throw new Error(`Unrecognized request Method ${options.method}`);
        }
        options[key] = data;
        const {
            headers,
            query = null,
            method,
            module = this.getFullyQualifiedClassName(),
            moduleName = this.getName(),
            body,
            responseType = 'pool',
            ...extraOpts
        } = options;

        const reqOptions = {
            method,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                ...headers
            },
            ...extraOpts
        };


        let defaultContentType = 'application/json';

        // if a body object is passed, automatically stringify it.
        if (body) {
            const types = [FormData, Blob, ArrayBuffer, URLSearchParams, DataView];
            if (typeof body == 'object' && !(types.includes(body.constructor))) {
                reqOptions.body = JSON.stringify(body);
            } else {
                // @see https://muffinman.io/uploading-files-using-fetch-multipart-form-data/
                // FormData, Blob, ArrayBuffer, TypedArray, URLSearchParams, DataView
                reqOptions.body = body;
                defaultContentType = '';
            }
        }

        if (defaultContentType && !reqOptions.headers['Content-Type']) {
            reqOptions.headers['Content-Type'] = defaultContentType;
        }

        let queryString = '';
        if (query) {
            const queryURL = new URLSearchParams();

            for (const [key, value] of Object.entries(query)) {
                if (Array.isArray(value)) {
                    value.forEach(innerValue => queryURL.append(key, innerValue));
                }
                else if(value === null) {
                    queryURL.append(key, '');
                }
                //doesn't work with empty Objects
                else if (typeof value === 'object') {
                    for (const [innerKey, innerValue] of Object.entries(value)) {
                        queryURL.append(key + '[' + innerKey + ']', String(innerValue));
                    }
                }
                else if (value !== undefined) {
                    queryURL.append(key, value.toString());
                }
            }

            // Convert to encoded string and prepend with ?
            queryString = queryURL.toString();
            queryString = queryString && `?${queryString}`;
        }

        const {
            origin, pathname, search
        } = window.location;

        const endpointURL = new URL(pathname + queryString, origin);
        endpointURL.searchParams.get('schema') || endpointURL.searchParams.set('schema', (new URLSearchParams(search).get('schema') || ''));
        endpointURL.searchParams.set('module', module); // for the server-side module to know which module is calling
        endpointURL.searchParams.set('moduleName', moduleName); // for the server-side module to know the name of the module
        endpointURL.searchParams.set('method', ajaxMethod);

        // console.debug('fetch', endpointURL.toString(), reqOptions);
        let responseHandler;
        switch(responseType) {
            case "pool":
                responseHandler = this.parseAjaxResponse.bind(this);
                break;
            case 'raw':
                responseHandler = x => x;
                break;
            default:
                const responseTypeEncoded = encodeURI(responseType);
                const encoded = responseTypeEncoded === responseType ? '' : ' (encoded)';
                throw new Error(`Unrecognized response type ${responseTypeEncoded}${encoded} requested`);
        }
        const promise = fetch(endpointURL, reqOptions).then(responseHandler,
            error => this.isAbortError(error) ? this.onFetchAborted(error) : this.onFetchNetworkError(error));
        //add a default handler
        promise.then = this.getThenMod(this.onAjax_UnhandledException).bind(promise);
        return promise;
    }

    isAbortError = error =>
        error?.name === 'AbortError' ||
        (typeof DOMException !== 'undefined' &&
            error instanceof DOMException &&
            error.name === 'AbortError');

    /** The caller's signal cancelled the request before a response arrived; the return value resolves the request. */
    onFetchAborted = () => {};

    onFetchNetworkError = error => alert('Netzwerkfehler');

    onAjax_UnhandledException = e =>
    {
        if(this.isAbortError(e)) return;

        if (e instanceof PoolAjaxResponseError) {
            console.warn('Caught unhandled Ajax Error of Server-type: ' + e.serverSideType);
            if (e.cause) console.warn(e.cause)
        } else
            console.warn('Caught Unhandled Error during handling an ajax-request')
        console.warn(e);
    }

    getThenMod = (handler) =>
    {
        const thenMod = function (onFulfilled, onRejected) {
            onRejected ??= e => {//create delegating handler
                //handle rejection
                if (newPromise.hasNext)//closure magic!
                    throw e//pass on to the next promise in the chain
                else//end of chain -> default Handler
                    handler(e);
            }
            //Execute default and inject delegating handler
            const newPromise = Object.getPrototypeOf(this).then.apply(this, [onFulfilled, onRejected]);
            this.hasNext = true;
            //Pass the modification on to the next Promise in the chain
            newPromise.then = thenMod.bind(newPromise);//more closure magic
            return newPromise;
        };
        return thenMod;
    }

    /**
     * Parses the response and analyzes the status code.
     *
     * @param {Response} response
     * @returns {Promise<*>}
     */
    async parseAjaxResponse(response)
    {
        const status = response.status;
        if (500 <= status && status < 600) {//Server error
            const contentType = response.headers.get('Content-Type') || '';
            if (contentType.includes('application/json')) {
                const {error, data} = await this.parseJSON(response);
                throw new PoolAjaxResponseError(error?.message ?? 'Internal server error', data, error?.type ?? 'internal');
            }
            throw new PoolAjaxResponseError(await response.text(), null, 'internal');
        }
        switch (status) {
            case 200: {
                // if a body response exists, parse and extract the possible properties
                const {data, error, success} = await this.parseJSON(response);
                if (!success) // trigger a new exception to capture later on request call site
                    // notice: the pool responds with an error.type and error.message
                    throw new PoolAjaxResponseError(error.message, data, error.type);
                else // Otherwise, simply resolve the received data
                    return data;
            }
            case 204://No-Content Header
                return undefined;
            case 401://(Re)authorization required
                return await this.onAjax_ReAuthorizationRequired(response);
            case 404:
                return await this.onAjax_404(response);
            case 403://Access denied (Modul)
                return await this.onAjax_ModuleAccessDenied(response);
            case 405://Access denied (Method e.g. save)
                return await this.onAjax_MethodAccessDenied(response);
            default:
                let data, error;
                try {
                    ({error, data} = await this.parseJSON(response));
                } catch (e){}
                throw new PoolAjaxResponseError(error?.message ?? `Status ${status}`, data, error?.type ?? "unknown");
        }
    }

    onAjax_ReAuthorizationRequired = async response => alert('Session expired');
    onAjax_404 = async response => console.error(`Ajax-Method at ${response.url} not found`);
    /**should be rare as this module was fetched beforehand to be able to make this call*/
    onAjax_ModuleAccessDenied = async response => alert('Access to Module denied');
    onAjax_MethodAccessDenied = async response => alert('Access to Method denied');

    /**
     * should be used (overwritten) to redraw the corresponding html element (necessary for module configurator)
     * @param options
     */
    redraw(options = {})
    {
    }

    /**
     * Returns predefined moduleSelector
     *
     * @returns {string}
     */
    getModuleSelector()
    {
        return this.moduleSelector;
    }

    /**
     * Returns the element property
     * @return {HTMLElement|null}
     */
    getRootElement()
    {
        this.#rootElement ??= this.element();
        return this.#rootElement;
    }

    /**
     * Returns selected element within the root / module element. if no selector is given, it should return self (=the top root / module element)
     * @see document.querySelector
     * @param {string} selector
     * @returns {HTMLElement|null}
     */
    element(selector = '')
    {
        return document.querySelector(`${this.moduleSelector}${(selector) ? ' ' + selector : ''}`);
    }

    /**
     * Search html element by id within the root / module element
     *
     * @param {string} id
     * @returns {HTMLElement}
     * @see moduleSelector
     */
    elementById(id = '')
    {
        return document.getElementById(this.name + id);
    }

    /**
     * Search a html element by name within the root / module element
     *
     * @param {string} name
     * @returns {HTMLElement}
     * @see moduleSelector
     */
    elementByName(name)
    {
        return this.element(`[name='${name}']`);
    }

    /**
     * Search html elements by name within the root / module element
     *
     * @param {string} name
     * @returns {NodeListOf<Element>}
     * @see moduleSelector
     */
    elementsByName(name)
    {
        return this.elements(`[name='${name}']`);
    }

    /**
     * Search html elements by selector within the root / module element
     *
     * @param selectors
     * @returns {NodeListOf<Element>}
     * @see moduleSelector
     */
    elements(...selectors)
    {
        const selector = selectors.map(s => this.moduleSelector + ' ' + s).join(', ');
        return document.querySelectorAll(selector);
    }

    /**
     * Sets the parent module
     * @param {GUI_Module|null} parent
     * @return {GUI_Module}
     */
    setParent(parent)
    {
        if(parent instanceof GUI_Module) {
            this.#parent = parent;
        }
        return this;
    }

    /**
     * Returns the parent module
     * @return {null|GUI_Module}
     */
    getParent()
    {
        return this.#parent;
    }

    /**
     * Creates a new unique GUI_Module. Makes the module globally known with $ in front of the name
     *
     * @param {string} GUIClassName
     * @param {string} name
     * @param {string} fullyQualifiedClassName - currently only used for Ajax calls
     * @param {string|null} parentModuleName
     * @param {object} initOptions
     * @returns {GUI_Module}
     */
    static createGUIModule(GUIClassName, name, fullyQualifiedClassName = '', parentModuleName = null, initOptions = {}) {
        const app = Weblication.getInstance();
        if (app.module_exists(name)) {
            return app.getModule(name);
        }

        let myClass;
        if (typeof GUIClassName == 'function') {
            myClass = GUIClassName;
        } else {
            if (!Weblication.classMapping[GUIClassName]) {
                throw new Error(`Class ${GUIClassName} is not registered. Please make sure to register your Module.`);
            }
            myClass = Weblication.classMapping[GUIClassName];
        }

        /** @type {GUI_Module} module */
        const module = new myClass(name);
        module.setFullyQualifiedClassName(fullyQualifiedClassName);
        ready(() => {
            module.markAsPoolModule();
            if(app.module_exists(parentModuleName)) {
                module.setParent(app.getModule(parentModuleName));
            }
            module.init(initOptions);
        });
        return module;
    }
}
console.debug('GUI_Module.js loaded');
