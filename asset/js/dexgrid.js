(() => {
    "use strict";

    const root = document.querySelector("#dexgrid");
    if (!root || !window.Tabulator) return;

    const endpoint = root.dataset.endpoint;
    let csrfToken = root.dataset.csrf;
    const bootstrap = JSON.parse(document.querySelector("#dexgrid-bootstrap").textContent);
    if (!bootstrap || !bootstrap.initialItems || !bootstrap.vocabularies || !bootstrap.options) {
        throw new Error("DexGrid bootstrap data is incomplete.");
    }
    const storageKey = "cursodex.dexgrid.cart.v1";
    const columnStorageKey = "cursodex.dexgrid.columns.v1";
    const titleWidthStorageKey = "cursodex.dexgrid.title_width.v1";
    const proposalsWidthStorageKey = "cursodex.dexgrid.proposals_width.v1";
    const defaultTitleWidth = 280;
    const defaultProposalsWidth = 410;
    const readStoredWidth = (key, fallback, min, max) => {
        try {
            const raw = Number(localStorage.getItem(key));
            if (Number.isFinite(raw) && raw >= min && raw <= max) {
                return Math.round(raw);
            }
        } catch {}
        return fallback;
    };
    const columnOptions = [
        { field: "is_public", label: "Estado" },
        { field: "category", label: "Categoría" },
        { field: "provider", label: "Proveedor" },
        { field: "level", label: "Nivel" },
        { field: "credential", label: "Credencial" },
        { field: "language", label: "Idioma" },
        { field: "duration", label: "Duración" },
        { field: "keywords", label: "Keywords" },
        { field: "keywords_count", label: "N.º keywords" },
        { field: "description", label: "Descripción" },
        { field: "description_length", label: "Long. descripción" },
        { field: "source_url", label: "URL fuente" },
        { field: "slug", label: "Slug" },
        { field: "editor", label: "Editor" },
        { field: "is_free", label: "Acceso gratuito" },
        { field: "has_thumbnail", label: "Miniatura" },
        { field: "created", label: "Creado" },
        { field: "modified", label: "Modificado" },
        { field: "links", label: "Enlaces" },
    ];
    const standardColumnFields = [
        "is_public", "category", "provider", "level", "credential", "language",
        "duration", "keywords", "keywords_count", "description", "links",
    ];
    const filterFields = [
        { field: "category", label: "Categoría", type: "list" },
        { field: "provider", label: "Proveedor", type: "list" },
        { field: "level", label: "Nivel", type: "list" },
        { field: "credential", label: "Credencial", type: "list" },
        { field: "language", label: "Idioma", type: "list" },
        { field: "visibility", label: "Visibilidad", type: "list" },
        { field: "has_thumbnail", label: "Miniatura", type: "list" },
        { field: "is_free", label: "Acceso gratuito", type: "list" },
        { field: "title", label: "Título", type: "text" },
        { field: "description", label: "Descripción", type: "text" },
        { field: "keywords", label: "Keywords", type: "text" },
        { field: "source_url", label: "URL fuente", type: "text" },
        { field: "slug", label: "Slug", type: "text" },
        { field: "duration", label: "Duración", type: "text" },
        { field: "publisher", label: "Publisher", type: "text" },
        { field: "id", label: "ID", type: "number" },
        { field: "description_length", label: "Long. descripción", type: "number" },
        { field: "created", label: "Creado", type: "date" },
        { field: "modified", label: "Modificado", type: "date" },
    ];
    const commonLanguageCodes = ["es", "en", "pt", "fr", "ar", "de", "it", "id", "tet", "und"];
    const languageCodePattern = /^[a-z]{2,3}$/i;
    const filterOperatorOptions = {
        list: [
            ["eq", "es igual a"], ["neq", "no es igual a"],
            ["is_empty", "está vacío"], ["is_not_empty", "no está vacío"],
        ],
        text: [
            ["contains", "contiene"], ["not_contains", "no contiene"],
            ["eq", "es igual a"], ["neq", "no es igual a"],
            ["starts_with", "empieza por"], ["ends_with", "termina en"],
            ["is_empty", "está vacío"], ["is_not_empty", "no está vacío"],
        ],
        comparison: [
            ["eq", "="], ["neq", "!="], ["lt", "<"],
            ["lte", "<="], ["gt", ">"], ["gte", ">="],
        ],
    };
    let cart = {};
    let proposalTableReady = false;
    let quality = "all";
    let lastPreview = null;
    let vocab = bootstrap.vocabularies;
    let filterOptions = bootstrap.options;
    let counts = {};
    let serverRows = new Map();
    let reapplyingCart = false;
    let appliedFilterRules = [];
    let appliedFilterLogic = "AND";
    let filterRules = [];
    let nextFilterRuleId = 0;
    let lastTotal = Number(bootstrap.initialItems.total) || 0;
    let bootstrapRequestPending = true;
    let visibleColumns = new Set(standardColumnFields);
    let activeCell = null;
    let jobInFlight = false;
    let previewInFlight = false;
    let storageWarningShown = false;
    let loaderAnalysis = null;
    const editableFields = new Set([
        "title", "is_public", "category", "level", "language",
        "duration", "keywords", "description",
    ]);
    const filters = document.querySelector("#dexgrid-filters");
    const customFilterPanel = document.querySelector("#dexgrid-custom-filters");
    const customFilterToggle = document.querySelector("#dexgrid-filter-toggle");
    const customFilterCount = document.querySelector("#dexgrid-filter-count");
    let customFiltersOpen = false;

    function syncCustomFilterPanel() {
        const ruleCount = filterRules.length || appliedFilterRules.length;
        if (ruleCount > 0) customFiltersOpen = true;
        customFilterPanel.hidden = !customFiltersOpen;
        customFilterToggle.setAttribute("aria-expanded", String(customFiltersOpen));
        customFilterCount.hidden = ruleCount === 0;
        customFilterCount.textContent = `(${ruleCount})`;
    }

    customFilterToggle.addEventListener("click", () => {
        if (filterRules.length || appliedFilterRules.length) {
            customFiltersOpen = true;
        } else {
            customFiltersOpen = !customFiltersOpen;
        }
        syncCustomFilterPanel();
    });

    try {
        const storedColumns = JSON.parse(localStorage.getItem(columnStorageKey) || "null");
        if (Array.isArray(storedColumns)) {
            visibleColumns = new Set(storedColumns.filter((field) =>
                columnOptions.some((column) => column.field === field)
            ));
        }
    } catch {
        visibleColumns = new Set(standardColumnFields);
    }

    try {
        cart = JSON.parse(localStorage.getItem(storageKey) || "{}");
        if (!cart || Array.isArray(cart) || typeof cart !== "object") cart = {};
    } catch {
        cart = {};
    }

    const escapeHtml = (value) => String(value ?? "").replace(/[&<>"']/g, (char) => ({
        "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;",
    }[char]));
    const alertBox = document.querySelector("#dexgrid-alert");
    let alertTimer;
    const showAlert = (message, type = "info") => {
        alertBox.textContent = message;
        alertBox.dataset.type = type;
        window.clearTimeout(alertTimer);
        alertTimer = window.setTimeout(() => {
            alertBox.textContent = "";
            delete alertBox.dataset.type;
        }, 6000);
    };
    const saveCart = () => {
        try {
            localStorage.setItem(storageKey, JSON.stringify(cart));
        } catch {
            if (!storageWarningShown) {
                showAlert("El carrito sigue disponible en memoria, pero el navegador no pudo persistirlo por falta de espacio.", "warning");
                storageWarningShown = true;
            }
        }
        renderCartBar();
        if (proposalTableReady) {
            requestAnimationFrame(refreshProposalCards);
        }
    };
    const normalizeValue = (field, value) => {
        if (field === "is_public") return Boolean(value);
        if (field === "language") return String(value ?? "").trim().toLowerCase();
        if (field === "keywords") {
            const values = Array.isArray(value) ? value : String(value ?? "").split(";");
            return values.map((part) => String(part).trim()).filter(Boolean);
        }
        return String(value ?? "");
    };
    const fieldLabels = {
        title: "Título",
        category: "Categoría",
        level: "Nivel",
        credential: "Credencial",
        language: "Idioma",
        duration: "Duración",
        keywords: "Keywords",
        description: "Descripción",
        is_public: "Visibilidad",
        lifecycle_action: "Acción de ciclo de vida",
        delete: "Eliminación",
    };
    function humanValue(field, value) {
        if (field === "is_public") return value ? "Público" : "Privado";
        if (field === "delete") {
            return value === "deleted" ? "Eliminado" : value === "present" ? "Curso existente" : "(vacío)";
        }
        if (field === "lifecycle_action") {
            return value === "tombstone_closed" ? "Registrar lápida del curso retirado" : String(value ?? "");
        }
        const values = [];
        const collect = (part) => {
            if (part === null || part === undefined) return;
            if (Array.isArray(part)) {
                part.forEach(collect);
                return;
            }
            if (typeof part === "object") {
                const label = part["@value"] ?? part["o:label"] ?? part.display_title
                    ?? part.label ?? part.value ?? part["@id"];
                if (label !== undefined && label !== part) collect(label);
                else Object.values(part).forEach(collect);
                return;
            }
            const text = String(part).trim();
            if (text) values.push(text);
        };
        collect(value);
        const readable = [...new Set(values)].join("; ");
        return readable || "(vacío)";
    }
    const currentValue = (row, field) => normalizeValue(field, row[field]);
    const cartFields = (entry) => entry.action === "delete" ? [] : Object.keys(entry.fields || {});

    function renderCartBar() {
        const bar = document.querySelector("#dexgrid-cartbar");
        const count = Object.keys(cart).length;
        bar.hidden = count === 0;
        bar.classList.toggle("has-changes", count > 0);
        document.querySelector("#dexgrid-cart-count").textContent = String(count);
        document.querySelector("#dexgrid-cart-label").textContent =
            count === 1 ? "curso modificado" : "cursos modificados";
        document.querySelector("#dexgrid-dry-run").disabled = count === 0 || jobInFlight || previewInFlight;
    }

    function setField(row, field, value, proposalRef = null, options = {}) {
        const id = String(row.id);
        value = normalizeValue(field, value);
        const serverRow = serverRows.get(id) || row;
        const original = currentValue(serverRow, field);
        const existing = cart[id] || { action: "update", fields: {}, before: {} };
        existing.title = String(serverRow.title || row.title || existing.title || "");
        if (
            !proposalRef
            && Object.values(existing.proposal_refs || {}).some((reference) =>
                reference.field !== field && !(field === "is_public" && reference.field === "lifecycle")
            )
        ) {
            if (field === "is_public") row.is_public = Boolean(serverRow.is_public);
            else row[field] = serverRow[field];
            showAlert("Retira las propuestas IA del carrito antes de añadir otro cambio a este curso.", "warning");
            table.updateData([row]);
            return false;
        }
        if (existing.proposal_refs) {
            for (const [proposalId, reference] of Object.entries(existing.proposal_refs)) {
                if (reference.field === field || (field === "is_public" && reference.field === "lifecycle")) {
                    delete existing.proposal_refs[proposalId];
                }
            }
            if (!Object.keys(existing.proposal_refs).length) delete existing.proposal_refs;
        }
        if (!(field in existing.before)) existing.before[field] = original;
        if (JSON.stringify(value) === JSON.stringify(normalizeValue(field, existing.before[field]))) {
            delete existing.fields[field];
            delete existing.before[field];
        } else {
            existing.action = "update";
            existing.fields[field] = value;
        }
        if (!Object.keys(existing.fields).length && existing.action !== "delete") delete cart[id];
        else cart[id] = existing;
        if (proposalRef && cart[id]) {
            cart[id].proposal_refs = cart[id].proposal_refs || {};
            cart[id].proposal_refs[String(proposalRef.proposal_id)] = proposalRef;
        }
        if (field === "is_public") row.is_public = Boolean(value);
        else row[field] = value;
        if (options.save !== false) saveCart();
        if (options.update !== false) table.updateData([row]);
        return true;
    }

    function optionsFor(field) {
        const terms = field === "category" ? vocab.category?.terms
            : field === "level" ? vocab.level?.terms
                : field === "credential" ? vocab.credential?.terms : [];
        return (terms || []).reduce((result, term) => {
            result[term] = term;
            return result;
        }, field === "level" ? { "": "(Vacío)" } : {});
    }

    function updateSelect(select, terms, firstLabel) {
        const selected = select.value;
        select.replaceChildren(new Option(firstLabel, ""));
        for (const term of terms || []) select.add(new Option(term, term));
        select.value = selected;
    }

    updateSelect(filters.elements.category, vocab.category?.terms, "Todas");
    updateSelect(filters.elements.level, vocab.level?.terms, "Todos");
    updateSelect(filters.elements.credential, vocab.credential?.terms, "Todas");
    updateSelect(filters.elements.provider, filterOptions.provider, "Todos");
    const languageOptions = [...new Set([
        ...commonLanguageCodes,
        ...(filterOptions.language || [])
            .filter((value) => languageCodePattern.test(String(value)))
            .map((value) => String(value).toLowerCase()),
    ])].sort();
    const languageDatalist = document.querySelector("#dexgrid-language-options");
    languageDatalist.replaceChildren(...languageOptions.map((value) => new Option(value, value)));
    document.querySelector("#dexgrid-export-count").textContent = String(lastTotal);
    if (bootstrap.initialItems.quality) {
        counts = bootstrap.initialItems.quality;
        document.querySelectorAll("[data-count]").forEach((node) => {
            node.textContent = String(counts[node.dataset.count] ?? 0);
        });
    }
    renderFilterRules();

    function filterChoices(field) {
        const values = field === "category" ? vocab.category?.terms
            : field === "level" ? vocab.level?.terms
                : field === "credential" ? vocab.credential?.terms
                    : field === "language" ? languageOptions : filterOptions[field] || [];
        return (values || []).map((value) => {
            const label = field === "visibility"
                ? (value === "public" ? "Público" : "Privado")
                : field === "has_thumbnail"
                    ? (value === "1" ? "Sí" : "No")
                    : field === "is_free"
                        ? (["true", "1", "yes", "sí", "si"].includes(String(value).toLowerCase()) ? "Sí" : "No")
                        : value;
            return { value: String(value), label: String(label) };
        });
    }

    function createFilterSelect(options, selected, placeholder = "Selecciona…") {
        const select = document.createElement("select");
        select.add(new Option(placeholder, ""));
        options.forEach(([value, label]) => select.add(new Option(label, value)));
        select.value = selected;
        return select;
    }

    function renderFilterRules() {
        const container = document.querySelector("#dexgrid-filter-rules");
        container.replaceChildren();
        filterRules.forEach((rule, index) => {
            const row = document.createElement("div");
            row.className = "dexgrid-filter-rule";
            const fieldDef = filterFields.find((entry) => entry.field === rule.field) || filterFields[0];
            const fieldSelect = createFilterSelect(
                filterFields.map((field) => [field.field, field.label]),
                rule.field,
                "Campo"
            );
            const operatorSet = fieldDef.type === "list"
                ? filterOperatorOptions.list
                : fieldDef.type === "text"
                    ? filterOperatorOptions.text : filterOperatorOptions.comparison;
            const operatorSelect = createFilterSelect(operatorSet, rule.operator, "Operador");
            const fieldLabel = document.createElement("label");
            fieldLabel.append("Campo", fieldSelect);
            const operatorLabel = document.createElement("label");
            operatorLabel.append("Operador", operatorSelect);
            const valueLabel = document.createElement("label");
            valueLabel.append("Valor");
            const requiresValue = !["is_empty", "is_not_empty"].includes(rule.operator);
            valueLabel.classList.toggle("is-empty-value", !requiresValue);
            valueLabel.setAttribute("aria-hidden", String(!requiresValue));
            let valueControl;
            if (requiresValue && fieldDef.type === "list" && rule.field !== "language") {
                const choices = filterChoices(rule.field).map((choice) => [choice.value, choice.label]);
                valueControl = createFilterSelect(choices, rule.value);
            } else if (requiresValue) {
                valueControl = document.createElement("input");
                valueControl.type = fieldDef.type === "number" ? "number"
                    : fieldDef.type === "date" ? "date" : "text";
                if (rule.field === "language") {
                    valueControl.maxLength = 3;
                    valueControl.pattern = "[a-zA-Z]{2,3}";
                    valueControl.setAttribute("list", "dexgrid-language-options");
                } else if (fieldDef.type === "number") {
                    valueControl.min = rule.field === "id" ? "1" : "0";
                    valueControl.step = "1";
                } else if (fieldDef.type === "text") {
                    valueControl.maxLength = 240;
                }
                valueControl.value = rule.value;
            } else {
                valueControl = document.createElement("input");
                valueControl.type = "text";
                valueControl.hidden = true;
                valueControl.disabled = true;
            }
            const updateRuleValue = () => {
                if (rule.field === "language") {
                    valueControl.value = valueControl.value.trim().toLowerCase();
                }
                rule.value = valueControl.value;
            };
            valueControl.addEventListener("input", updateRuleValue);
            valueControl.addEventListener("change", updateRuleValue);
            valueLabel.append(valueControl);
            const remove = document.createElement("button");
            remove.type = "button";
            remove.className = "button dexgrid-filter-remove";
            remove.textContent = "×";
            remove.setAttribute("aria-label", "Quitar regla");
            remove.addEventListener("click", () => {
                filterRules = filterRules.filter((entry) => entry.id !== rule.id);
                renderFilterRules();
            });
            fieldSelect.addEventListener("change", () => {
                rule.field = fieldSelect.value;
                rule.operator = "eq";
                rule.value = "";
                renderFilterRules();
            });
            operatorSelect.addEventListener("change", () => {
                rule.operator = operatorSelect.value;
                rule.value = "";
                renderFilterRules();
            });
            row.append(fieldLabel, operatorLabel, valueLabel, remove);
            container.append(row);
        });
        syncCustomFilterPanel();
    }

    function setFilterError(message = "") {
        const error = document.querySelector("#dexgrid-filter-error");
        error.textContent = message;
        error.hidden = !message;
    }

    function currentVisibleColumns() {
        return columnOptions.filter((column) => visibleColumns.has(column.field)).map((column) => column.field);
    }

    async function getJson(url, options = {}) {
        const response = await fetch(url, { credentials: "same-origin", ...options });
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || `HTTP ${response.status}`);
        return result;
    }

    async function refreshCsrfToken() {
        const response = await fetch(`${endpoint}/csrf`, {
            credentials: "same-origin",
            cache: "no-store",
            headers: { "X-Requested-With": "XMLHttpRequest", Accept: "application/json" },
        });
        const result = await response.json();
        if (!response.ok || typeof result.csrf !== "string" || !result.csrf) {
            throw new Error(result.error || `No se pudo renovar el token CSRF (HTTP ${response.status}).`);
        }
        csrfToken = result.csrf;
        root.dataset.csrf = csrfToken;
        root.setAttribute("data-csrf", csrfToken);
    }

    async function postWithCsrf(url, options) {
        for (let attempt = 0; attempt < 2; attempt++) {
            const headers = new Headers(options.headers || {});
            headers.set("X-Csrf-Token", csrfToken);
            const response = await fetch(url, {
                credentials: "same-origin",
                ...options,
                headers,
            });
            const result = await response.json();
            if (
                attempt === 0
                && response.status === 403
                && String(result.error || "").toLowerCase().includes("csrf")
            ) {
                await refreshCsrfToken();
                continue;
            }
            if (!response.ok) throw new Error(result.error || `HTTP ${response.status}`);
            return result;
        }
        throw new Error("No se pudo renovar el token CSRF.");
    }

    const filterValues = () => Object.fromEntries(new FormData(filters).entries());
    const changedIds = () => Object.keys(cart).map(Number);
    const cartOnly = () => document.querySelector("#dexgrid-changed-filter").checked;
    const updateExportCount = (total) => {
        lastTotal = Math.max(0, Number(total) || 0);
        document.querySelector("#dexgrid-export-count").textContent = String(lastTotal);
    };

    async function fetchPage(url, config, params) {
        const order = Array.isArray(params.sort) ? params.sort[0] : null;
        if (bootstrapRequestPending) {
            bootstrapRequestPending = false;
            const values = filterValues();
            const isDefaultRequest = Number(params.page || 1) === 1
                && Number(params.size || 50) === 50
                && !order
                && quality === "all"
                && !cartOnly()
                && !appliedFilterRules.length
                && Object.values(values).every((value) => String(value) === "");
            if (isDefaultRequest) {
                const result = bootstrap.initialItems;
                updateExportCount(result.total);
                serverRows = new Map(result.data.map((row) => [String(row.id), row]));
                if (reconcileCartProposalRows(result.data)) saveCart();
                return {
                    ...result,
                    data: result.data.map((row) => {
                        const change = cart[String(row.id)];
                        return change?.action === "delete" ? row : { ...row, ...(change?.fields || {}) };
                    }),
                    last_page: Math.max(1, result.last_page || 1),
                    last_row: Number(result.last_row ?? result.total ?? result.data.length),
                };
            }
        }
        const query = new URLSearchParams({
            ...filterValues(),
            quality,
            page: String(params.page || 1),
            per_page: String(params.size || 50),
        });
        if (appliedFilterRules.length) {
            query.set("filters_json", JSON.stringify(appliedFilterRules));
            query.set("filters_logic", appliedFilterLogic);
        }
        if (order) {
            query.set("sort", order.field);
            query.set("direction", order.dir);
        }
        if (cartOnly()) {
            const ids = changedIds();
            if (!ids.length) {
                serverRows.clear();
                updateExportCount(0);
                document.querySelector("#dexgrid-empty-cart").hidden = false;
                return { data: [], last_page: 1, last_row: 0 };
            }
            query.set("only_cart", "1");
            query.set("cart_ids", ids.join(","));
        }
        document.querySelector("#dexgrid-empty-cart").hidden = true;
        const result = cartOnly()
            ? await getJson(`${url}/items`, {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify(Object.fromEntries(query.entries())),
            })
            : await getJson(`${url}/items?${query}`);
        updateExportCount(result.total);
        if (result.quality && Object.keys(result.quality).length) {
            counts = result.quality;
            document.querySelectorAll("[data-count]").forEach((node) => {
                node.textContent = String(counts[node.dataset.count] ?? 0);
            });
        }
        serverRows = new Map(result.data.map((row) => [String(row.id), row]));
        if (reconcileCartProposalRows(result.data)) saveCart();
        const rows = result.data.map((row) => {
            const change = cart[String(row.id)];
            return change?.action === "delete" ? row : { ...row, ...(change?.fields || {}) };
        });
        return {
            ...result,
            data: rows,
            last_page: Math.max(1, result.last_page || 1),
            last_row: Number(result.last_row ?? result.total ?? rows.length),
        };
    }

    const keywordEditor = (cell, onRendered, success, cancel) => {
        const input = document.createElement("input");
        input.type = "text";
        input.value = (cell.getValue() || []).join("; ");
        input.className = "dexgrid-editor";
        let finished = false;
        onRendered(() => input.focus());
        input.addEventListener("keydown", (event) => {
            if (event.key === "Escape") {
                finished = true;
                cancel();
            }
            if (event.key === "Enter") {
                event.preventDefault();
                finished = true;
                success(input.value);
            }
        });
        input.addEventListener("blur", () => {
            if (!finished) success(input.value);
        });
        return input;
    };

    const publicEditor = (cell, onRendered, success, cancel) => {
        const input = document.createElement("input");
        input.type = "checkbox";
        input.checked = Boolean(cell.getValue());
        input.className = "dexgrid-public-editor";
        onRendered(() => input.focus());
        input.addEventListener("change", () => success(input.checked));
        input.addEventListener("keydown", (event) => {
            if (event.key === "Escape") cancel();
        });
        return input;
    };

    const truncateFormatter = (cell) => {
        const value = String(cell.getValue() ?? "");
        return `<span class="dexgrid-truncate" title="${escapeHtml(value)}">${escapeHtml(value)}</span>`;
    };
    const auditGranularityLabels = {
        full_course: "Curso",
        micro_course: "Micro",
        guided_lab: "Lab",
        reference_guide: "Gu\u00eda",
    };
    const auditBloomLabels = {
        "0_recordar": "Recordar",
        "1_comprender": "Comprender",
        "2_aplicar": "Aplicar",
        "3_analizar": "Analizar",
        "4_evaluar": "Evaluar",
        "5_crear": "Crear",
    };
    const renderCourseAuditChips = (audit) => {
        if (!audit || typeof audit !== "object" || !audit.verdict) return null;
        const rowEl = document.createElement("div");
        rowEl.className = "dexgrid-audit-chips";
        const addChip = (text, tone = "", tip = "") => {
            const chip = document.createElement("span");
            chip.className = `dexgrid-audit-chip${tone ? ` is-${tone}` : ""}`;
            chip.textContent = text;
            if (tip) chip.title = tip;
            rowEl.append(chip);
        };
        if (audit.verdict === "not_a_course") {
            const scoreTxt = Number.isInteger(audit.score) ? ` (${audit.score})` : "";
            addChip(`No-curso${scoreTxt}`, "danger", audit.non_course_category ? `Flash s1: ${audit.non_course_category}` : "Marcado por Flash s1 como no-curso");
            return rowEl;
        }
        if (audit.verdict === "uncertain") {
            const scoreTxt = Number.isInteger(audit.score) ? ` (${audit.score})` : "";
            addChip(`Dudoso${scoreTxt}`, "warn", "Veredicto incierto en auditor\u00eda Flash s1");
        }
        const gran = auditGranularityLabels[audit.granularity];
        if (gran) addChip(gran, "", `Granularidad Flash s1: ${audit.granularity}`);
        if (typeof audit.estimated_hours === "number" && audit.estimated_hours > 0) {
            const h = Number.isInteger(audit.estimated_hours) ? String(audit.estimated_hours) : audit.estimated_hours.toFixed(1).replace(/\.0$/, "");
            addChip(`${h} h`, "", audit.hours_source === "explicit" ? "Duraci\u00f3n expl\u00edcita en fuente" : "Duraci\u00f3n estimada por Flash s1");
        }
        const bloom = auditBloomLabels[audit.bloom_peak];
        if (bloom) addChip(bloom, "", `Pico cognitivo Bloom: ${bloom}`);
        if (audit.isced_f_code) {
            addChip(`CINE ${audit.isced_f_code}`, "cine", audit.isced_f_label ? `UNESCO CINE-F 2013: ${audit.isced_f_code} \u2014 ${audit.isced_f_label}` : `UNESCO CINE-F ${audit.isced_f_code}`);
        }
        return rowEl.childElementCount ? rowEl : null;
    };
    const courseTitleFormatter = (cell) => {
        const row = cell.getRow().getData();
        const value = String(cell.getValue() ?? "");
        const container = document.createElement("div");
        container.className = "dexgrid-title-cell";
        const title = document.createElement("span");
        title.className = "dexgrid-title-text";
        title.title = value;
        title.textContent = value;
        container.append(title);
        const itemId = Number(row.id);
        if (Number.isSafeInteger(itemId) && itemId > 0) {
            const link = document.createElement("a");
            link.className = "dexgrid-profile-link";
            link.href = `/admin/dex-profiles/item/${itemId}`;
            link.textContent = "Ficha IA";
            link.addEventListener("click", (event) => event.stopPropagation());
            container.append(link);
        }
        const auditChips = renderCourseAuditChips(row.course_audit);
        if (auditChips) container.append(auditChips);
        return container;
    };
    const keywordFormatter = (cell) => {
        const value = (cell.getValue() || []).join("; ");
        return `<span class="dexgrid-truncate" title="${escapeHtml(value)}">${escapeHtml(value)}</span>`;
    };

    const linkFormatter = (cell) => {
        const row = cell.getRow().getData();
        const safeSource = (() => {
            try {
                const url = new URL(row.source_url);
                return ["https:", "http:"].includes(url.protocol) ? url.href : "";
            } catch {
                return "";
            }
        })();
        const links = [
            [`/admin/item/${row.id}`, "Admin"],
            [row.slug ? `/curso/${encodeURIComponent(row.slug)}` : "", "Curso"],
            [safeSource, "Fuente"],
        ].filter(([href]) => href);
        return `<span class="dexgrid-links">${links.map(([href, label]) =>
            `<a href="${escapeHtml(href)}" target="_blank" rel="noopener noreferrer">${label}</a>`
        ).join("")}</span>`;
    };

    const proposalFieldLabels = {
        category: "Categoría",
        level: "Nivel",
        description: "Descripción",
        lifecycle: "Estado",
    };
    const proposalLifecycleLabels = {
        publish_ready: "Publicar borrador",
        replace_retired_cohort: "Publicar reemplazo y retirar edición anterior",
        tombstone_closed: "Aplicar lápida (cohorte cerrada)",
        unpublish_expired: "Retirar curso vencido",
    };
    const proposalSummaryText = (value) => String(value ?? "").trim() || "(vacío)";
    const evidenceTierLabels = {
        alta_temario: "Temario completo",
        full_syllabus: "Temario completo",
        high_syllabus: "Temario completo",
        medium_syllabus: "Temario",
        low_syllabus: "Temario",
        temario_completo: "Temario completo",
        syllabus: "Temario",
        alta_descripcion: "Descripción",
        media_descripcion: "Descripción",
        baja_descripcion: "Descripción",
        description: "Descripción",
        description_only: "Descripción",
        solo_titulo: "Solo título",
        baja_titulo: "Solo título",
        title: "Solo título",
        title_only: "Solo título",
    };
    const proposalFormatter = (cell) => {
        const container = document.createElement("div");
        container.className = "dexgrid-proposals";
        const tabulatorRow = cell.getRow();
        const row = tabulatorRow.getData();
        const proposals = Array.isArray(row.proposals) ? row.proposals : [];
        if (!proposals.length) {
            container.textContent = "—";
            return container;
        }
        for (const proposal of proposals) {
            const card = document.createElement("article");
            card.className = "dexgrid-proposal";
            if (proposalIsInCart(row, proposal)) card.classList.add("is-in-cart");
            const heading = document.createElement("div");
            heading.className = "dexgrid-proposal-heading";
            const badge = document.createElement("span");
            badge.className = `dexgrid-proposal-badge ${proposal.status === "applied" ? "is-applied" : ""}`;
            badge.textContent = proposalFieldLabels[proposal.field_name] || "Propuesta";
            heading.append(badge);
            if (proposal.field_name === "category" && proposal.flash_consensus) {
                const consensusBadge = document.createElement("span");
                const isAgree = proposal.flash_consensus === "agree";
                const code = String(proposal.flash_isced_code || "");
                const cineDesc = proposal.flash_isced_label ? `${code} (${proposal.flash_isced_label})` : code;
                consensusBadge.className = `dexgrid-proposal-consensus ${isAgree ? "is-agree" : "is-diverge"}`;
                consensusBadge.textContent = isAgree ? `\u2713 Pro+Flash ${code}` : `\u26a0 Flash ${code}`;
                consensusBadge.title = isAgree
                    ? `Doble consenso con voto ciego Flash CINE-F ${cineDesc}`
                    : `Voto ciego Flash CINE-F difiere: ${cineDesc}`;
                heading.append(consensusBadge);
            }
            const confidence = document.createElement("span");
            confidence.className = "dexgrid-proposal-confidence";
            confidence.textContent = `Confianza ${proposal.confidence}`;
            heading.append(confidence);
            if (proposal.stale) {
                const stale = document.createElement("span");
                stale.className = "dexgrid-proposal-warning";
                stale.textContent = "Desactualizada (Stale)";
                heading.append(stale);
            }
            if (proposal.manual_override) {
                const manual = document.createElement("span");
                manual.className = "dexgrid-proposal-warning";
                manual.textContent = "Con curación manual previa";
                heading.append(manual);
            }
            card.append(heading);

            const summary = document.createElement("p");
            summary.className = "dexgrid-proposal-summary";
            const currentSummary = proposal.field_name === "lifecycle"
                ? (proposal.current_value_now === "public" ? "Publicado" : "Privado")
                : proposalSummaryText(proposal.current_value_now);
            const proposedSummary = proposal.proposal_kind === "lifecycle"
                ? proposalLifecycleLabels[proposal.proposed_value] || String(proposal.proposed_value)
                : proposalSummaryText(proposal.proposed_value);
            summary.textContent = `${currentSummary} → ${proposedSummary}`;
            card.append(summary);

            const details = document.createElement("details");
            const detailsSummary = document.createElement("summary");
            const diffOps = Array.isArray(proposal.diff_ops) ? proposal.diff_ops : [];
            detailsSummary.textContent = diffOps.length
                ? "Ver diff, temario y evidencia"
                : "Ver temario y evidencia";
            details.addEventListener("click", (event) => event.stopPropagation());
            detailsSummary.addEventListener("click", (event) => event.stopPropagation());
            details.addEventListener("toggle", () => {
                requestAnimationFrame(() => tabulatorRow.normalizeHeight());
            });
            details.append(detailsSummary);
            if (diffOps.length) {
                const diffSection = document.createElement("section");
                diffSection.className = "dexgrid-proposal-detail-section";
                const diffHeading = document.createElement("h4");
                diffHeading.textContent = "Cambio en descripción (Diff)";
                const diff = document.createElement("div");
                diff.className = "dexgrid-proposal-diff";
                for (const operation of diffOps) {
                    const operationType = String(operation.op || operation.type || "equal");
                    const appendDiffText = (tag, text) => {
                        const node = document.createElement(tag);
                        node.textContent = String(text ?? "");
                        diff.append(node);
                    };
                    if (operationType === "delete" || operationType === "removed") {
                        appendDiffText("del", operation.text ?? operation.old);
                    } else if (operationType === "insert" || operationType === "added") {
                        appendDiffText("ins", operation.text ?? operation.new);
                    } else if (operationType === "replace") {
                        appendDiffText("del", operation.old);
                        appendDiffText("ins", operation.new);
                    } else {
                        appendDiffText("span", operation.text);
                    }
                }
                diffSection.append(diffHeading, diff);
                details.append(diffSection);
            }

            const context = proposal.analysis_context || {};
            const appendPreview = (label, value) => {
                const parts = Array.isArray(value)
                    ? value.map((part) => String(part ?? "").trim()).filter(Boolean)
                    : String(value ?? "").split(" • ").map((part) => part.trim()).filter(Boolean);
                if (!parts.length) return;
                const section = document.createElement("section");
                section.className = "dexgrid-proposal-detail-section";
                const title = document.createElement("h4");
                title.textContent = label;
                const list = document.createElement("ul");
                parts.forEach((part) => {
                    const item = document.createElement("li");
                    item.textContent = part;
                    list.append(item);
                });
                section.append(title, list);
                details.append(section);
            };
            appendPreview("Temario", context.syllabus_modules ?? context.syllabus_preview);
            appendPreview("Competencias", context.teaches_preview);

            if (context.evidence_quote) {
                const quoteSection = document.createElement("section");
                quoteSection.className = "dexgrid-proposal-detail-section";
                const quoteHeading = document.createElement("h4");
                quoteHeading.textContent = "Cita de evidencia";
                const quote = document.createElement("blockquote");
                quote.textContent = String(context.evidence_quote);
                quoteSection.append(quoteHeading, quote);
                details.append(quoteSection);
            }

            const metadata = document.createElement("p");
            metadata.className = "dexgrid-proposal-metadata";
            const metadataValues = [];
            const tierValue = String(context.evidence_tier || "").trim().toLowerCase();
            const evidenceTier = evidenceTierLabels[tierValue]
                || (tierValue.includes("temario") || tierValue.includes("syllabus") ? "Temario completo"
                    : tierValue.includes("descripcion") || tierValue.includes("description") ? "Descripción"
                        : tierValue.includes("titulo") || tierValue.includes("title") ? "Solo título" : "");
            if (evidenceTier) metadataValues.push(`Evidencia: ${evidenceTier}`);
            if (context.vendor_product) metadataValues.push(`Producto: ${String(context.vendor_product)}`);
            if (typeof context.enrollment_open === "boolean") {
                metadataValues.push(`Inscripción abierta: ${context.enrollment_open ? "Sí" : "No"}`);
            }
            if (context.expiration_date) metadataValues.push(`Expira: ${String(context.expiration_date)}`);
            if (metadataValues.length) {
                const labelNode = document.createElement("strong");
                labelNode.textContent = "Detalles: ";
                metadata.append(labelNode, document.createTextNode(metadataValues.join(" · ")));
                details.append(metadata);
            }
            card.append(details);

            const actions = document.createElement("div");
            actions.className = "dexgrid-proposal-actions";
            if (proposal.status === "pending") {
                const accept = document.createElement("button");
                accept.type = "button";
                const inCart = proposalIsInCart(row, proposal);
                accept.className = `button dexgrid-proposal-accept${inCart ? " is-in-cart" : ""}`;
                accept.textContent = inCart ? "✓ En carrito" : "Aceptar";
                accept.disabled = jobInFlight;
                accept.addEventListener("click", (event) => {
                    event.stopPropagation();
                    const changed = inCart
                        ? removeProposalFromCart(row, proposal)
                        : queueProposal(row, proposal, { allowForce: true });
                    if (changed) {
                        requestAnimationFrame(() => {
                            if (tabulatorRow.getElement().isConnected) tabulatorRow.normalizeHeight();
                        });
                    }
                });
                const dismiss = document.createElement("button");
                dismiss.type = "button";
                dismiss.className = "button dexgrid-proposal-dismiss";
                dismiss.textContent = "Descartar IA";
                dismiss.title = "Rechazar permanentemente esta sugerencia de la IA";
                dismiss.disabled = jobInFlight;
                dismiss.addEventListener("click", (event) => {
                    event.stopPropagation();
                    dismissProposals([proposal.id], tabulatorRow);
                });
                actions.append(accept, dismiss);
            } else if (proposal.status === "applied" && proposal.apply_group_id) {
                const undo = document.createElement("button");
                undo.type = "button";
                undo.className = "button";
                undo.textContent = "Deshacer último cambio aplicado";
                undo.disabled = jobInFlight;
                undo.addEventListener("click", (event) => {
                    event.stopPropagation();
                    undoProposal(proposal);
                });
                actions.append(undo);
            }
            card.append(actions);
            container.append(card);
        }
        return container;
    };
    function proposalIsInCart(row, proposal) {
        const entry = cart[String(row.id)];
        if (!entry) return false;
        if (proposal.proposal_kind === "field") {
            const field = String(proposal.field_name);
            return entry.action !== "delete"
                && Object.hasOwn(entry.fields || {}, field)
                && JSON.stringify(normalizeValue(field, entry.fields[field]))
                    === JSON.stringify(normalizeValue(field, proposal.proposed_value));
        }
        if (proposal.proposed_value === "tombstone_closed") {
            return entry.action === "update"
                && entry.lifecycle_action === "tombstone_closed"
                && entry.fields?.is_public === false;
        }
        if (proposal.proposed_value === "replace_retired_cohort") {
            const replacementId = String(proposal.analysis_context?.replaces_item_id || "");
            return entry.action !== "delete"
                && entry.fields?.is_public === true
                && cart[replacementId]?.action === "delete";
        }
        const expectedVisibility = proposal.proposed_value === "publish_ready";
        return (proposal.proposed_value === "publish_ready" || proposal.proposed_value === "unpublish_expired")
            && entry.action !== "delete"
            && Object.hasOwn(entry.fields || {}, "is_public")
            && Boolean(entry.fields.is_public) === expectedVisibility;
    }

    function removeProposalFromCart(row, proposal) {
        const proposalId = String(proposal.id);
        const removedEntries = [];
        const proposedValue = String(proposal.proposed_value);
        const expectedFields = proposal.proposal_kind === "field"
            ? [[String(row.id), String(proposal.field_name), proposal.proposed_value]]
            : proposedValue === "publish_ready"
                ? [[String(row.id), "is_public", true]]
                : proposedValue === "unpublish_expired"
                    ? [[String(row.id), "is_public", false]]
                    : proposedValue === "replace_retired_cohort"
                        ? [[String(row.id), "is_public", true]]
                        : proposedValue === "tombstone_closed"
                            ? [[String(row.id), "is_public", false]]
                            : [];
        if (proposedValue === "replace_retired_cohort") {
            expectedFields.push([String(proposal.analysis_context?.replaces_item_id || ""), "delete", true]);
        }
        for (const [itemId, entry] of Object.entries(cart)) {
            const expected = expectedFields.find(([expectedId]) => expectedId === itemId);
            const reference = entry.proposal_refs?.[proposalId];
            const matchesSuggestedChange = expected && (expected[1] === "delete"
                ? entry.action === "delete"
                : entry.action !== "delete"
                    && Object.hasOwn(entry.fields || {}, expected[1])
                    && JSON.stringify(normalizeValue(expected[1], entry.fields[expected[1]]))
                        === JSON.stringify(normalizeValue(expected[1], expected[2])));
            if (!reference && !matchesSuggestedChange) continue;
            removedEntries.push([itemId, {
                ...entry,
                fields: { ...(entry.fields || {}) },
                before: { ...(entry.before || {}) },
                proposal_refs: { ...(entry.proposal_refs || {}) },
            }]);
            if (reference) {
                delete entry.proposal_refs[proposalId];
                if (!Object.keys(entry.proposal_refs).length) delete entry.proposal_refs;
            }
            if (entry.action === "delete") {
                if (!entry.proposal_refs) delete cart[itemId];
                continue;
            }
            if (proposedValue === "tombstone_closed" && itemId === String(row.id)) {
                delete entry.lifecycle_action;
            }
            const field = reference?.field === "lifecycle" ? "is_public" : reference?.field
                || expected?.[1];
            if (!field || field === "delete") continue;
            delete entry.fields[field];
            delete entry.before[field];
            if (!Object.keys(entry.fields || {}).length && !entry.proposal_refs) delete cart[itemId];
        }
        if (!removedEntries.length) return false;
        saveCart();
        renderCart();
        if (cartOnly()) reloadTable();
        else restoreCartRows(removedEntries);
        requestAnimationFrame(refreshProposalCards);
        showAlert("Propuesta retirada del carrito.", "success");
        return true;
    }

    function refreshProposalCards() {
        if (!proposalTableReady) return;
        table.getRows("active").forEach((row) => {
            const cell = row.getCell("proposals");
            if (!cell) return;
            cell.getElement().replaceChildren(proposalFormatter(cell));
            row.normalizeHeight();
        });
    }

    const dataColumnSettings = {
        is_public: { formatter: "tickCross", editor: publicEditor, width: 92, frozen: true, formatterParams: { allowEmpty: false, tickElement: "Público", crossElement: "Privado" } },
        category: { headerSort: false, editor: "list", editorParams: { valuesLookup: () => optionsFor("category"), clearable: false }, minWidth: 240 },
        provider: { headerSort: false, minWidth: 160 },
        level: { headerSort: false, editor: "list", editorParams: { valuesLookup: () => optionsFor("level"), clearable: true }, minWidth: 130 },
        credential: { headerSort: false, editor: "list", editorParams: { valuesLookup: () => optionsFor("credential"), clearable: false }, minWidth: 190 },
        language: { headerSort: false, editor: "input", width: 90 },
        duration: { headerSort: false, editor: "input", width: 110 },
        keywords: { headerSort: false, editor: keywordEditor, width: 220, minWidth: 220, maxWidth: 220, formatter: keywordFormatter },
        keywords_count: { hozAlign: "right", width: 118, minWidth: 118 },
        description: { headerSort: false, editor: "textarea", editorParams: { elementAttributes: { rows: 5 } }, minWidth: 320, width: 320, maxWidth: 320, formatter: truncateFormatter, variableHeight: false },
        description_length: { hozAlign: "right", width: 136, minWidth: 136 },
        source_url: { headerSort: false, width: 250, formatter: truncateFormatter },
        slug: { headerSort: false, width: 220, formatter: truncateFormatter },
        editor: { headerSort: false, width: 170 },
        is_free: { headerSort: false, width: 130 },
        has_thumbnail: { headerSort: false, width: 110 },
        created: { width: 175 },
        modified: { width: 175 },
        links: { headerSort: false, width: 190, formatter: linkFormatter },
    };
    const tableColumns = [
        { formatter: "rowSelection", titleFormatter: "rowSelection", hozAlign: "center", headerSort: false, width: 40, frozen: true },
        { title: "ID", field: "id", width: 68, headerSort: true, frozen: true },
        {
            title: columnOptions[0].label,
            field: "is_public",
            visible: visibleColumns.has("is_public"),
            ...dataColumnSettings.is_public,
        },
        {
            title: "Título",
            field: "title",
            editor: "input",
            width: readStoredWidth(titleWidthStorageKey, defaultTitleWidth, 180, 680),
            minWidth: 180,
            maxWidth: 680,
            resizable: true,
            variableHeight: true,
            frozen: true,
            formatter: courseTitleFormatter,
        },
        {
            title: "Propuestas IA",
            field: "proposals",
            headerSort: false,
            width: readStoredWidth(proposalsWidthStorageKey, defaultProposalsWidth, 320, 780),
            minWidth: 320,
            maxWidth: 780,
            resizable: true,
            formatter: proposalFormatter,
            variableHeight: true,
        },
        ...columnOptions.filter(({ field }) => field !== "is_public").map(({ field, label }) => ({
            title: label,
            field,
            visible: visibleColumns.has(field),
            ...dataColumnSettings[field],
        })),
    ];

    const table = new Tabulator("#dexgrid-table", {
        height: "70vh",
        layout: "fitDataFill",
        editTriggerEvent: "dblclick",
        selectableRows: true,
        pagination: true,
        paginationMode: "remote",
        filterMode: "remote",
        sortMode: "remote",
        paginationSize: 50,
        ajaxURL: endpoint,
        ajaxRequestFunc: fetchPage,
        placeholder: "No hay cursos para estos filtros.",
        locale: "es-es",
        langs: {
            "es-es": {
                data: { loading: "Cargando cursos…", error: "Error" },
                pagination: {
                    first: "Primera",
                    first_title: "Primera página",
                    last: "Última",
                    last_title: "Última página",
                    prev: "Anterior",
                    prev_title: "Página anterior",
                    next: "Siguiente",
                    next_title: "Página siguiente",
                    page_size: "Filas por página",
                    page_title: "Mostrar página",
                    all: "Todas",
                    counter: {
                        showing: "Mostrando",
                        of: "de",
                        rows: "cursos",
                        pages: "páginas",
                    },
                },
            },
        },
        paginationCounter: (_pageSize, firstRow, _currentPage, totalRows) => {
            const first = totalRows ? firstRow : 0;
            const last = Math.min(totalRows, firstRow + _pageSize - 1);
            return `Mostrando ${first}–${last} de ${totalRows} cursos`;
        },
        index: "id",
        columns: tableColumns,
        rowFormatter(row) {
            const change = cart[String(row.getData().id)];
            row.getElement().classList.toggle("dexgrid-changed", Boolean(change));
        },
    });

    table.on("columnResized", (column) => {
        const field = column.getField();
        const width = Math.round(column.getWidth());
        if (field === "title") {
            try { localStorage.setItem(titleWidthStorageKey, String(width)); } catch {}
        } else if (field === "proposals") {
            try { localStorage.setItem(proposalsWidthStorageKey, String(width)); } catch {}
        }
        if (field === "title" || field === "proposals") {
            requestAnimationFrame(() => {
                table.getRows("active").forEach((row) => row.normalizeHeight());
            });
        }
    });

    document.querySelector("#dexgrid-table")?.addEventListener("dblclick", (event) => {
        const handle = event.target instanceof Element
            ? event.target.closest(".tabulator-header .tabulator-col-resize-handle")
            : null;
        if (!handle) return;
        event.stopPropagation();
        const titleHeader = handle.closest('[tabulator-field="title"]');
        const proposalsHeader = handle.closest('[tabulator-field="proposals"]');
        if (titleHeader) {
            try { localStorage.removeItem(titleWidthStorageKey); } catch {}
            table.getColumn("title")?.setWidth(defaultTitleWidth);
        } else if (proposalsHeader) {
            try { localStorage.removeItem(proposalsWidthStorageKey); } catch {}
            table.getColumn("proposals")?.setWidth(defaultProposalsWidth);
        }
        requestAnimationFrame(() => {
            table.getRows("active").forEach((row) => row.normalizeHeight());
        });
    }, true);

    function setActiveCell(cell) {
        if (activeCell) activeCell.getElement().classList.remove("dexgrid-paste-target");
        activeCell = null;
        const field = cell.getField();
        if (!editableFields.has(field)) return;
        activeCell = cell;
        cell.getElement().classList.add("dexgrid-paste-target");
    }

    table.on("cellClick", (_event, cell) => setActiveCell(cell));

    function parseClipboardTsv(text) {
        const rows = [];
        let row = [];
        let value = "";
        let quoted = false;
        for (let index = 0; index < text.length; index++) {
            const character = text[index];
            if (character === '"') {
                if (quoted && text[index + 1] === '"') {
                    value += '"';
                    index++;
                } else if (quoted || value === "") {
                    quoted = !quoted;
                } else {
                    value += character;
                }
            } else if (!quoted && character === "\t") {
                row.push(value);
                value = "";
            } else if (!quoted && (character === "\n" || character === "\r")) {
                if (character === "\r" && text[index + 1] === "\n") index++;
                row.push(value);
                rows.push(row);
                row = [];
                value = "";
            } else {
                value += character;
            }
        }
        row.push(value);
        if (row.some((cell) => cell !== "") || rows.length === 0) rows.push(row);
        return rows;
    }

    function pastedValue(field, rawValue) {
        const marker = rawValue.trim().toUpperCase();
        if (marker === "__VACIAR__" || marker === "__CLEAR__") {
            return field === "keywords" ? [] : field === "is_public" ? null : "";
        }
        if (rawValue.trim() === "") return null;
        if (field === "keywords") {
            return rawValue.split(";").map((part) => part.trim()).filter(Boolean);
        }
        if (field === "is_public") {
            const value = rawValue.trim().toLocaleLowerCase();
            if (["1", "true", "yes", "sí", "si", "public", "público", "publico"].includes(value)) return true;
            if (["0", "false", "no", "private", "privado"].includes(value)) return false;
            return undefined;
        }
        return rawValue;
    }

    document.addEventListener("paste", (event) => {
        if (
            !activeCell
            || event.target instanceof Element && event.target.closest("input, textarea, select, [contenteditable='true']")
        ) return;
        const clipboard = event.clipboardData?.getData("text/plain");
        if (!clipboard) return;
        const matrix = parseClipboardTsv(clipboard);
        const rows = table.getRows("active");
        const startRow = rows.findIndex((row) => String(row.getData().id) === String(activeCell.getRow().getData().id));
        const columns = table.getColumns()
            .filter((column) => column.isVisible())
            .map((column) => column.getField());
        const startColumn = columns.indexOf(activeCell.getField());
        if (startRow < 0 || startColumn < 0) return;
        const dataRows = matrix.filter((cells) => cells.some((cell) => cell !== ""));
        if (dataRows.length > rows.length - startRow) {
            event.preventDefault();
            showAlert(
                `El bloque tiene ${dataRows.length} filas, pero solo quedan ${rows.length - startRow} en esta página. Usa Cargar CSV (Loader) para asignar por ID.`,
                "warning",
            );
            return;
        }
        event.preventDefault();
        const updates = new Map();
        let skipped = 0;
        dataRows.forEach((cells, rowOffset) => {
            const tabRow = rows[startRow + rowOffset];
            const row = { ...tabRow.getData() };
            const id = String(row.id);
            for (let columnOffset = 0; columnOffset < cells.length; columnOffset++) {
                const field = columns[startColumn + columnOffset];
                if (!editableFields.has(field)) {
                    if (cells[columnOffset] !== "") skipped++;
                    continue;
                }
                const value = pastedValue(field, cells[columnOffset]);
                if (value === null) continue;
                if (value === undefined) {
                    skipped++;
                    continue;
                }
                if (["category", "level", "credential"].includes(field) && value !== "") {
                    const allowed = field === "category" ? vocab.category?.terms
                        : field === "level" ? vocab.level?.terms : vocab.credential?.terms;
                    if (!(allowed || []).includes(value)) {
                        skipped++;
                        continue;
                    }
                }
                const normalized = normalizeValue(field, value);
                const baseline = serverRows.get(id) || row;
                const existing = cart[id] || { action: "update", fields: {}, before: {} };
                existing.title = String(baseline.title || row.title || existing.title || "");
                if (!(field in existing.before)) existing.before[field] = currentValue(baseline, field);
                if (JSON.stringify(normalized) === JSON.stringify(normalizeValue(field, existing.before[field]))) {
                    delete existing.fields[field];
                    delete existing.before[field];
                } else {
                    existing.action = "update";
                    existing.fields[field] = normalized;
                }
                if (!Object.keys(existing.fields).length && existing.action !== "delete") delete cart[id];
                else cart[id] = existing;
                row[field] = field === "is_public" ? Boolean(normalized) : normalized;
                updates.set(id, row);
            }
        });
        if (updates.size) {
            table.updateData([...updates.values()]);
            saveCart();
            applyCartToLoadedRows();
        }
        showAlert(
            `${updates.size} filas procesadas${skipped ? ` · ${skipped} celdas no editables o inválidas omitidas` : ""}.`,
            skipped ? "warning" : "success",
        );
    });

    function applyCartToLoadedRows() {
        if (reapplyingCart) return;
        reapplyingCart = true;
        try {
            table.getRows("active").forEach((row) => {
                const data = row.getData();
                const entry = cart[String(data.id)];
                if (entry?.action === "update") {
                    const next = { ...data };
                    Object.entries(entry.fields || {}).forEach(([field, value]) => {
                        next[field] = normalizeValue(field, value);
                    });
                    if (JSON.stringify(next) !== JSON.stringify(data)) row.update(next);
                }
                row.getElement().classList.toggle("dexgrid-changed", Boolean(entry));
                row.getCells().forEach((cell) => {
                    const field = cell.getField();
                    cell.getElement().classList.toggle(
                        "dexgrid-cell-changed",
                        Boolean(entry && (entry.action === "delete" || field in (entry.fields || {})))
                    );
                });
                if (cartOnly() && !entry) row.delete();
            });
        } finally {
            reapplyingCart = false;
        }
    }

    function restoreCartRows(entries) {
        const updates = [];
        entries.forEach(([id, entry]) => {
            const tabulatorRow = table.getRow(Number(id));
            const original = serverRows.get(String(id));
            if (!tabulatorRow || !original) return;
            const removedFields = Object.keys(entry.fields || {});
            const values = Object.fromEntries(removedFields.map((field) => [field, original[field]]));
            const remaining = cart[String(id)];
            const changedFields = new Set(Object.keys(remaining?.fields || {}));
            tabulatorRow.getElement().classList.toggle("dexgrid-changed", Boolean(remaining));
            const fieldsToRefresh = entry.action === "delete"
                ? tabulatorRow.getCells().map((cell) => cell.getField())
                : [...new Set([...removedFields, ...changedFields])];
            fieldsToRefresh.forEach((field) => {
                const cell = tabulatorRow.getCell(field);
                if (!cell) return;
                cell.getElement().classList.toggle(
                    "dexgrid-cell-changed",
                    Boolean(remaining && (remaining.action === "delete" || changedFields.has(field)))
                );
            });
            updates.push({ id: String(id), row: tabulatorRow, values });
        });
        if (updates.length) {
            requestAnimationFrame(() => updates.forEach(({ id, row, values }) => {
                if (!row.getElement().isConnected) return;
                const current = cart[id];
                Object.entries(current?.fields || {}).forEach(([field, value]) => {
                    values[field] = normalizeValue(field, value);
                });
                if (Object.keys(values).length) row.update(values);
            }));
        }
    }

    table.on("cellEdited", (cell) => {
        const field = cell.getField();
        let value = cell.getValue();
        if (field === "language") {
            value = normalizeValue(field, value);
            if (!languageCodePattern.test(value)) {
                cell.restoreOldValue();
                showAlert("El idioma debe tener 2 o 3 letras.", "warning");
                return;
            }
        }
        setField(cell.getRow().getData(), field, value);
        if (cartOnly()) reloadTable();
        else applyCartToLoadedRows();
    });
    table.on("rowSelectionChanged", (data, rows) => {
        document.querySelector("#dexgrid-bulk-apply").disabled = rows.length === 0;
        updateProposalBulkActions(rows);
    });
    table.on("dataProcessed", () => {
        applyCartToLoadedRows();
        updateProposalBulkActions();
    });
    table.on("renderComplete", () => {
        applyCartToLoadedRows();
        updateProposalBulkActions();
    });
    proposalTableReady = true;
    document.querySelector("#dexgrid-bulk-apply").disabled = true;
    ["#dexgrid-ai-accept-fields", "#dexgrid-ai-publish", "#dexgrid-ai-tombstone", "#dexgrid-ai-dismiss"]
        .forEach((selector) => { document.querySelector(selector).disabled = true; });
    updateProposalBulkActions();
    const reloadTable = () => table.setData(endpoint);

    function saveVisibleColumns() {
        try {
            localStorage.setItem(columnStorageKey, JSON.stringify(currentVisibleColumns()));
        } catch {
            showAlert("No se pudo guardar la vista de columnas en este navegador.", "warning");
        }
    }

    function renderColumnOptions() {
        const container = document.querySelector("#dexgrid-column-options");
        container.replaceChildren();
        columnOptions.forEach(({ field, label }) => {
            const wrapper = document.createElement("label");
            const checkbox = document.createElement("input");
            checkbox.type = "checkbox";
            checkbox.checked = visibleColumns.has(field);
            checkbox.addEventListener("change", () => {
                if (checkbox.checked) {
                    visibleColumns.add(field);
                    table.getColumn(field)?.show();
                } else {
                    visibleColumns.delete(field);
                    table.getColumn(field)?.hide();
                }
                document.querySelector("#dexgrid-columns-count").textContent =
                    `${visibleColumns.size}/${columnOptions.length}`;
                saveVisibleColumns();
            });
            wrapper.append(checkbox, document.createTextNode(label));
            container.append(wrapper);
        });
        document.querySelector("#dexgrid-columns-count").textContent =
            `${visibleColumns.size}/${columnOptions.length}`;
    }

    function setVisibleColumns(fields) {
        visibleColumns = new Set(fields);
        columnOptions.forEach(({ field }) => {
            const column = table.getColumn(field);
            if (visibleColumns.has(field)) column?.show();
            else column?.hide();
        });
        saveVisibleColumns();
        renderColumnOptions();
    }

    function setPopover(button, popover, open) {
        popover.hidden = !open;
        button.setAttribute("aria-expanded", String(open));
    }

    const columnToggle = document.querySelector("#dexgrid-columns-toggle");
    const columnPopover = document.querySelector("#dexgrid-columns-popover");
    const exportToggle = document.querySelector("#dexgrid-export-toggle");
    const exportPopover = document.querySelector("#dexgrid-export-popover");
    const exportScope = document.querySelector("#dexgrid-export-scope");
    const exportLoaderDescription = document.querySelector("#dexgrid-export-loader-description");
    exportScope.addEventListener("change", () => {
        exportLoaderDescription.hidden = exportScope.value !== "loader";
    });
    columnToggle.addEventListener("click", () => {
        const open = columnPopover.hidden;
        setPopover(exportToggle, exportPopover, false);
        setPopover(columnToggle, columnPopover, open);
    });
    exportToggle.addEventListener("click", () => {
        const open = exportPopover.hidden;
        setPopover(columnToggle, columnPopover, false);
        setPopover(exportToggle, exportPopover, open);
    });
    document.querySelectorAll("[data-popover-close]").forEach((button) => {
        button.addEventListener("click", () => {
            setPopover(columnToggle, columnPopover, false);
            setPopover(exportToggle, exportPopover, false);
        });
    });
    document.addEventListener("click", (event) => {
        if (!event.target.closest(".dexgrid-popover-wrap")) {
            setPopover(columnToggle, columnPopover, false);
            setPopover(exportToggle, exportPopover, false);
        }
    });
    document.addEventListener("keydown", (event) => {
        if (event.key === "Escape") {
            setPopover(columnToggle, columnPopover, false);
            setPopover(exportToggle, exportPopover, false);
        }
    });
    document.querySelector("#dexgrid-columns-standard").addEventListener("click", () => {
        setVisibleColumns(standardColumnFields);
    });
    document.querySelector("#dexgrid-columns-all").addEventListener("click", () => {
        setVisibleColumns(columnOptions.map((column) => column.field));
    });
    renderColumnOptions();

    document.querySelector("#dexgrid-filter-add").addEventListener("click", () => {
        if (filterRules.length >= 25) return setFilterError("El máximo es de 25 reglas.");
        filterRules.push({ id: nextFilterRuleId++, field: "category", operator: "eq", value: "" });
        setFilterError();
        renderFilterRules();
    });
    document.querySelector("#dexgrid-filter-apply").addEventListener("click", () => {
        const invalid = filterRules.find((rule) =>
            !["is_empty", "is_not_empty"].includes(rule.operator) && !String(rule.value || "").trim()
        );
        if (invalid) {
            setFilterError("Completa el valor de cada regla antes de aplicar.");
            return;
        }
        const invalidLanguage = filterRules.find((rule) =>
            rule.field === "language"
            && !["is_empty", "is_not_empty"].includes(rule.operator)
            && !languageCodePattern.test(String(rule.value || "").trim())
        );
        if (invalidLanguage) {
            setFilterError("El idioma debe tener 2 o 3 letras.");
            return;
        }
        appliedFilterRules = filterRules.map(({ field, operator, value }) => ({
            field,
            operator,
            value: field === "language" ? String(value).trim().toLowerCase() : value,
        }));
        appliedFilterLogic = document.querySelector("#dexgrid-filters-logic").value === "OR" ? "OR" : "AND";
        setFilterError();
        reloadTable();
    });
    document.querySelector("#dexgrid-filter-clear").addEventListener("click", () => {
        filterRules = [];
        appliedFilterRules = [];
        appliedFilterLogic = "AND";
        document.querySelector("#dexgrid-filters-logic").value = "AND";
        setFilterError();
        renderFilterRules();
        reloadTable();
    });

    function exportUrl(format) {
        const query = new URLSearchParams({
            ...filterValues(),
            quality,
            page: "1",
            per_page: String(table.getPageSize() || 50),
            format,
            column_scope: document.querySelector("#dexgrid-export-scope").value,
        });
        if (appliedFilterRules.length) {
            query.set("filters_json", JSON.stringify(appliedFilterRules));
            query.set("filters_logic", appliedFilterLogic);
        }
        if (cartOnly()) {
            query.set("only_cart", "1");
            query.set("cart_ids", changedIds().join(","));
        }
        const sorter = table.getSorters()[0];
        if (sorter) {
            query.set("sort", sorter.field);
            query.set("direction", sorter.dir);
        }
        if (document.querySelector("#dexgrid-export-scope").value === "visible") {
            query.set("columns_json", JSON.stringify(currentVisibleColumns()));
        }
        return `${endpoint}/export?${query}`;
    }

    document.querySelectorAll("[data-export-format]").forEach((button) => {
        button.addEventListener("click", async () => {
            if (!lastTotal) {
                showAlert("No hay cursos para exportar con estos filtros.", "info");
                return;
            }
            setPopover(exportToggle, exportPopover, false);
            const url = exportUrl(button.dataset.exportFormat);
            if (!cartOnly() || changedIds().length <= 200) {
                window.location.assign(url);
                return;
            }
            button.disabled = true;
            try {
                const parsed = new URL(url, window.location.href);
                const payload = Object.fromEntries(parsed.searchParams.entries());
                const response = await fetch(`${endpoint}/export`, {
                    method: "POST",
                    credentials: "same-origin",
                    headers: { "Content-Type": "application/json", Accept: "*/*" },
                    body: JSON.stringify(payload),
                });
                if (!response.ok) {
                    const error = await response.json();
                    throw new Error(error.error || `HTTP ${response.status}`);
                }
                const objectUrl = URL.createObjectURL(await response.blob());
                const download = document.createElement("a");
                download.href = objectUrl;
                download.download = response.headers.get("Content-Disposition")?.match(/filename="([^"]+)"/i)?.[1]
                    || `dexgrid-reporte.${button.dataset.exportFormat}`;
                document.body.append(download);
                download.click();
                download.remove();
                window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
            } catch (error) {
                showAlert(`No se pudo descargar el reporte: ${error.message}`, "error");
            } finally {
                button.disabled = false;
            }
        });
    });

    const loaderDialog = document.querySelector("#dexgrid-loader-dialog");
    const loaderInput = document.querySelector("#dexgrid-loader-file");
    const loaderError = document.querySelector("#dexgrid-loader-error");
    const loaderResults = document.querySelector("#dexgrid-loader-results");
    const loaderFieldContainer = document.querySelector("#dexgrid-loader-fields");
    const loaderFileName = document.querySelector("#dexgrid-loader-file-name");
    const loaderClearFile = document.querySelector("#dexgrid-loader-clear-file");
    const loaderAnalyzeButton = document.querySelector("#dexgrid-loader-analyze");

    function resetLoader() {
        loaderInput.value = "";
        loaderFileName.textContent = "";
        loaderFileName.hidden = true;
        loaderClearFile.disabled = true;
        loaderError.textContent = "";
        loaderError.hidden = true;
        loaderResults.hidden = true;
        loaderAnalysis = null;
        document.querySelector("#dexgrid-loader-summary").textContent = "";
        document.querySelector("#dexgrid-loader-warnings").replaceChildren();
        loaderFieldContainer.replaceChildren();
        document.querySelector("#dexgrid-loader-ignore-empty").checked = true;
        loaderAnalyzeButton.disabled = jobInFlight;
        loaderAnalyzeButton.textContent = "Analizar CSV";
    }

    function updateLoaderFileBadge() {
        const file = loaderInput.files?.[0];
        if (!file) {
            loaderFileName.textContent = "";
            loaderFileName.hidden = true;
            loaderClearFile.disabled = true;
            return;
        }
        const size = file.size < 1024 * 1024
            ? `${Math.max(1, Math.ceil(file.size / 1024))} KB`
            : `${(file.size / (1024 * 1024)).toFixed(2)} MiB`;
        loaderFileName.textContent = `${file.name} · ${size}`;
        loaderFileName.hidden = false;
        loaderClearFile.disabled = false;
    }

    const loaderSelectedChanges = () => {
        if (!loaderAnalysis) return [];
        const selected = new Set(
            [...loaderFieldContainer.querySelectorAll("input:checked")].map((input) => input.value)
        );
        return loaderAnalysis.changes.map((change) => {
            const fields = Object.fromEntries(
                Object.entries(change.fields).filter(([field]) => selected.has(field))
            );
            const before = Object.fromEntries(
                Object.entries(change.before).filter(([field]) => selected.has(field))
            );
            return { ...change, fields, before };
        }).filter((change) => Object.keys(change.fields).length);
    };
    const updateLoaderCount = () => {
        const count = loaderSelectedChanges().length;
        const singular = count === 1;
        document.querySelector("#dexgrid-loader-load").textContent =
            `Cargar ${count} ${singular ? "curso" : "cursos"} al carrito`;
        document.querySelector("#dexgrid-loader-simulate").disabled = count === 0 || jobInFlight;
        document.querySelector("#dexgrid-loader-load").disabled = count === 0 || jobInFlight;
    };
    const loaderFormatSummary = (summary) => {
        const delimiter = summary.delimiter === ";" ? "punto y coma"
            : summary.delimiter === "\t" ? "tabulador" : "coma";
        const unknown = Array.isArray(summary.unknown_ids) ? summary.unknown_ids.length : 0;
        return `${summary.rows_read} filas · separador: ${delimiter} · ${summary.encoding}`
            + ` · ${summary.matched_ids} IDs válidos · ${summary.changed_courses} con cambios`
            + ` · ${summary.unchanged_courses} sin cambios · ${summary.ignored_empty_cells} celdas vacías ignoradas`
            + ` · ${unknown} IDs desconocidos · ${summary.ignored_columns.length} columnas ignoradas`;
    };
    const renderLoaderAnalysis = (result) => {
        loaderAnalysis = result;
        loaderResults.hidden = false;
        document.querySelector("#dexgrid-loader-summary").textContent = loaderFormatSummary(result.summary);
        const warnings = document.querySelector("#dexgrid-loader-warnings");
        warnings.replaceChildren();
        if (result.summary.warnings.length) {
            const list = document.createElement("ul");
            result.summary.warnings.forEach((warning) => {
                const item = document.createElement("li");
                item.textContent = warning;
                list.append(item);
            });
            warnings.append(list);
        }
        loaderFieldContainer.replaceChildren();
        result.detected_editable_fields.forEach(({ field, label }) => {
            const wrapper = document.createElement("label");
            const checkbox = document.createElement("input");
            checkbox.type = "checkbox";
            checkbox.value = field;
            checkbox.checked = true;
            checkbox.addEventListener("change", updateLoaderCount);
            wrapper.append(checkbox, document.createTextNode(label));
            loaderFieldContainer.append(wrapper);
        });
        updateLoaderCount();
    };

    document.querySelector("#dexgrid-loader-open").addEventListener("click", () => {
        resetLoader();
        loaderDialog.showModal();
    });
    document.querySelector("#dexgrid-loader-select-file").addEventListener("click", () => loaderInput.click());
    loaderClearFile.addEventListener("click", resetLoader);
    document.querySelector("#dexgrid-loader-analyze").addEventListener("click", async (event) => {
        const file = loaderInput.files?.[0];
        if (!file) {
            loaderError.textContent = "Selecciona un archivo .csv.";
            loaderError.hidden = false;
            return;
        }
        if (!file.name.toLowerCase().endsWith(".csv")) {
            loaderError.textContent =
                "El Loader solo admite archivos .csv. Si trabajaste en Excel o Calc, guárdalo como CSV UTF-8 (*.csv) antes de subirlo.";
            loaderError.hidden = false;
            return;
        }
        const button = event.currentTarget;
        button.disabled = true;
        button.textContent = "Analizando…";
        loaderError.hidden = true;
        loaderResults.hidden = true;
        loaderAnalysis = null;
        const formData = new FormData();
        formData.append("file", file);
        formData.append("ignore_empty", document.querySelector("#dexgrid-loader-ignore-empty").checked ? "1" : "0");
        try {
            const result = await postWithCsrf(`${endpoint}/parse-loader`, {
                method: "POST",
                headers: { Accept: "application/json" },
                body: formData,
            });
            renderLoaderAnalysis(result);
        } catch (error) {
            loaderError.textContent = error.message;
            loaderError.hidden = false;
        } finally {
            button.disabled = jobInFlight;
            button.textContent = "Analizar CSV";
        }
    });

    const loaderDrop = document.querySelector("#dexgrid-loader-drop");
    ["dragenter", "dragover"].forEach((name) => loaderDrop.addEventListener(name, (event) => {
        event.preventDefault();
        loaderDrop.classList.add("is-dragging");
    }));
    ["dragleave", "drop"].forEach((name) => loaderDrop.addEventListener(name, (event) => {
        event.preventDefault();
        loaderDrop.classList.remove("is-dragging");
    }));
    loaderDrop.addEventListener("drop", (event) => {
        if (event.dataTransfer?.files?.length) {
            loaderInput.files = event.dataTransfer.files;
            loaderInput.dispatchEvent(new Event("change", { bubbles: true }));
        }
    });

    function addLoaderChangesToCart() {
        if (jobInFlight) return 0;
        const changes = loaderSelectedChanges();
        if (!changes.length) return 0;
        if (document.querySelector("#dexgrid-loader-cart-mode").value === "replace") cart = {};
        const visibleUpdates = new Map();
        let skippedDeletes = 0;
        changes.forEach((change) => {
            const id = String(change.id);
            const existing = cart[id] || { action: "update", fields: {}, before: {} };
            if (existing.action === "delete") {
                skippedDeletes++;
                return;
            }
            existing.title = String(change.title || existing.title || "");
            Object.entries(change.fields).forEach(([field, value]) => {
                if (!(field in existing.before)) existing.before[field] = change.before[field];
                const normalized = normalizeValue(field, value);
                if (JSON.stringify(normalized) === JSON.stringify(normalizeValue(field, existing.before[field]))) {
                    delete existing.fields[field];
                    delete existing.before[field];
                } else {
                    existing.fields[field] = normalized;
                }
            });
            if (!Object.keys(existing.fields).length) delete cart[id];
            else cart[id] = existing;
            const row = table.getRow(Number(id));
            if (row) {
                const rowData = { ...row.getData(), ...existing.fields };
                visibleUpdates.set(id, rowData);
            }
        });
        if (visibleUpdates.size) table.updateData([...visibleUpdates.values()]);
        saveCart();
        if (skippedDeletes) {
            showAlert(`${skippedDeletes} cursos ya marcados para eliminar no se sustituyeron por cambios del Loader.`, "warning");
        }
        return changes.length - skippedDeletes;
    }

    document.querySelector("#dexgrid-loader-load").addEventListener("click", () => {
        const count = addLoaderChangesToCart();
        if (!count) return;
        loaderAnalysis.applied = true;
        showAlert(`${count} cursos añadidos al carrito.`, "success");
        loaderDialog.close();
    });
    document.querySelector("#dexgrid-loader-simulate").addEventListener("click", async () => {
        const count = addLoaderChangesToCart();
        if (!count) return;
        loaderAnalysis.applied = true;
        loaderDialog.close();
        await runDryRun();
    });

    loaderInput.addEventListener("change", () => {
        loaderAnalysis = null;
        loaderResults.hidden = true;
        loaderError.hidden = true;
        updateLoaderFileBadge();
    });

    document.querySelectorAll("[data-close]").forEach((button) => {
        button.addEventListener("click", () => button.closest("dialog").close());
    });
    document.querySelectorAll(".dexgrid-wrap dialog").forEach((dialog) => {
        dialog.addEventListener("click", (event) => {
            if (event.target !== dialog) return;
            const bounds = dialog.getBoundingClientRect();
            if (
                event.clientX < bounds.left || event.clientX > bounds.right
                || event.clientY < bounds.top || event.clientY > bounds.bottom
            ) {
                dialog.close();
            }
        });
    });

    document.querySelectorAll(".dexgrid-quality button").forEach((button) => {
        button.addEventListener("click", () => {
            if (button.dataset.quality === "proposals") {
                quality = "all";
                filters.elements.proposal_filter.value = "all";
            } else {
                quality = button.dataset.quality;
            }
            document.querySelectorAll(".dexgrid-quality button").forEach((item) => item.classList.toggle("active", item === button));
            reloadTable();
        });
    });
    filters.addEventListener("change", (event) => {
        const languageFilter = filters.elements.language;
        if (event.target === languageFilter) {
            languageFilter.value = languageFilter.value.trim().toLowerCase();
            const invalid = languageFilter.value && !languageCodePattern.test(languageFilter.value);
            languageFilter.setCustomValidity(invalid ? "El idioma debe tener 2 o 3 letras." : "");
            if (invalid) {
                languageFilter.reportValidity();
                return;
            }
        }
        reloadTable();
    });
    filters.addEventListener("submit", (event) => event.preventDefault());
    filters.querySelector('[name="search"]').addEventListener("input", () => {
        clearTimeout(filters.searchTimer);
        filters.searchTimer = setTimeout(reloadTable, 300);
    });
    document.querySelector("#dexgrid-page-size").addEventListener("change", (event) => {
        table.setPageSize(Number(event.target.value));
    });
    document.querySelector("#dexgrid-changed-filter").addEventListener("change", reloadTable);

    document.querySelector("#dexgrid-bulk-field").addEventListener("change", (event) => {
        const field = event.target.value;
        const select = document.querySelector("#dexgrid-bulk-value");
        const languageInput = document.querySelector("#dexgrid-bulk-language");
        const values = field === "category" ? vocab.category?.terms
            : field === "level" ? ["", ...(vocab.level?.terms || [])]
                : field === "credential" ? vocab.credential?.terms
                    : field === "language" ? []
                        : field === "is_public" ? ["true", "false"] : [];
        const isLanguage = field === "language";
        select.hidden = isLanguage || !values.length;
        select.required = !isLanguage && values.length > 0;
        languageInput.hidden = !isLanguage;
        languageInput.required = isLanguage;
        languageInput.setCustomValidity("");
        if (isLanguage && !languageInput.value) languageInput.value = "es";
        select.replaceChildren(...values.map((value) => new Option(
            field === "is_public" ? (value === "true" ? "Público" : "Privado") : (value || "(Vacío)"),
            value,
        )));
    });
    document.querySelector("#dexgrid-bulk-apply").addEventListener("click", () => {
        const field = document.querySelector("#dexgrid-bulk-field").value;
        const languageInput = document.querySelector("#dexgrid-bulk-language");
        const value = field === "language"
            ? languageInput.value.trim().toLowerCase()
            : document.querySelector("#dexgrid-bulk-value").value;
        const selected = table.getSelectedRows();
        if (!field || !selected.length) return showAlert("Selecciona filas y una acción.");
        if (field === "language") {
            languageInput.value = value;
            const invalid = !languageCodePattern.test(value);
            languageInput.setCustomValidity(invalid ? "El idioma debe tener 2 o 3 letras." : "");
            if (invalid) {
                languageInput.reportValidity();
                return;
            }
        }
        selected.forEach((tabRow) => {
            const row = tabRow.getData();
            if (field === "delete") {
                const id = String(row.id);
                cart[id] = {
                    action: "delete",
                    fields: {},
                    before: {},
                    title: String(serverRows.get(id)?.title || row.title || ""),
                };
                return;
            }
            const next = field === "is_public" ? value === "true" : value;
            setField(row, field, next);
        });
        saveCart();
        reloadTable();
    });

    function renderCart() {
        const content = document.querySelector("#dexgrid-cart-content");
        if (!Object.keys(cart).length) {
            content.textContent = "No hay cambios en el carrito.";
            return;
        }
        const rows = Object.entries(cart).flatMap(([id, entry]) => {
            const title = entry.title || serverRows.get(id)?.title || "(título no cargado)";
            const course = `<strong>${escapeHtml(id)}</strong><span class="dexgrid-course-title">${escapeHtml(title)}</span>`;
            if (entry.action === "delete") {
                return [`<tr class="dexgrid-delete"><td>${course}</td><td>Eliminación</td><td>Curso existente → Eliminado</td><td><button type="button" data-remove="${escapeHtml(id)}">Quitar curso</button></td></tr>`];
            }
            return cartFields(entry).map((field) =>
                `<tr><td>${course}</td><td>${escapeHtml(fieldLabels[field] || field)}</td><td>${escapeHtml(humanValue(field, entry.before[field]))} → ${escapeHtml(humanValue(field, entry.fields[field]))}</td><td><button type="button" data-remove-field="${escapeHtml(id)}" data-field="${escapeHtml(field)}">Quitar cambio</button></td></tr>`
            );
        }).join("");
        content.innerHTML =
            `<table class="dexgrid-diff"><thead><tr><th>Curso</th><th>Campo</th><th>Antes → después</th><th>Acción</th></tr></thead><tbody>${rows}</tbody></table>`;
        document.querySelectorAll("[data-remove]").forEach((button) => button.addEventListener("click", () => {
            const id = button.dataset.remove;
            const removed = cart[id];
            delete cart[id];
            saveCart();
            renderCart();
            if (cartOnly()) reloadTable();
            else if (removed) restoreCartRows([[id, removed]]);
        }));
        document.querySelectorAll("[data-remove-field]").forEach((button) => button.addEventListener("click", () => {
            const id = button.dataset.removeField;
            const entry = cart[id];
            if (!entry) return;
            const field = button.dataset.field;
            const removed = { fields: { [field]: entry.fields[field] } };
            delete entry.fields[field];
            delete entry.before[field];
            if (!Object.keys(entry.fields).length) delete cart[id];
            saveCart();
            renderCart();
            if (cartOnly()) reloadTable();
            else restoreCartRows([[id, removed]]);
        }));
    }
    document.querySelector("#dexgrid-cart-open").addEventListener("click", () => {
        renderCart();
        document.querySelector("#dexgrid-cart-dialog").showModal();
    });
    document.querySelector("#dexgrid-cart-clear").addEventListener("click", () => {
        const removed = Object.entries(cart);
        cart = {};
        saveCart();
        if (cartOnly()) reloadTable();
        else restoreCartRows(removed);
    });

    function requestId() {
        return Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, "0")).join("");
    }
    function changesPayload() {
        return Object.entries(cart).map(([itemId, entry]) => ({
            item_id: Number(itemId),
            action: entry.action,
            fields: entry.fields || {},
            ...(entry.lifecycle_action ? { lifecycle_action: entry.lifecycle_action } : {}),
        }));
    }
    function storedProposalReferences(entry) {
        const stored = entry?.proposal_refs;
        const pairs = Array.isArray(stored)
            ? stored.map((reference, index) => [String(index), reference])
            : stored && typeof stored === "object"
                ? Object.entries(stored)
                : [];
        return pairs.flatMap(([key, reference]) => {
            const object = reference && typeof reference === "object" ? reference : {};
            const rawId = object.proposal_id ?? object.proposalId ?? object.id
                ?? (/^[1-9]\d*$/.test(key) ? key : reference);
            const proposalId = Number(rawId);
            if (!Number.isSafeInteger(proposalId) || proposalId < 1) return [];
            const rawField = object.field ?? object.field_name ?? null;
            const field = rawField === "" ? null : rawField === "is_public" ? "lifecycle" : rawField;
            return [{
                proposal_id: proposalId,
                field,
                force: object.force === true,
            }];
        });
    }

    function proposalMatchesCartEntry(row, entry, proposal) {
        if (proposal.status !== "pending" || !entry) return [];
        const action = entry.action || "update";
        const fields = entry.fields && typeof entry.fields === "object" ? entry.fields : {};
        if (proposal.proposal_kind === "field") {
            const field = String(proposal.field_name || "");
            if (
                action !== "delete"
                && field
                && Object.hasOwn(fields, field)
                && JSON.stringify(normalizeValue(field, fields[field]))
                    === JSON.stringify(normalizeValue(field, proposal.proposed_value))
            ) {
                return [String(row.id)];
            }
            return [];
        }

        const proposedValue = String(proposal.proposed_value || "");
        if (proposedValue === "tombstone_closed") {
            return action === "update"
                && entry.lifecycle_action === "tombstone_closed"
                && normalizeValue("is_public", fields.is_public) === false
                ? [String(row.id)]
                : [];
        }
        if (proposedValue === "publish_ready" || proposedValue === "unpublish_expired") {
            const expected = proposedValue === "publish_ready";
            return action !== "delete"
                && Object.hasOwn(fields, "is_public")
                && normalizeValue("is_public", fields.is_public) === expected
                ? [String(row.id)]
                : [];
        }
        if (proposedValue === "replace_retired_cohort") {
            const oldId = Number(proposal.analysis_context?.replaces_item_id);
            const oldEntry = cart[String(oldId)];
            return action !== "delete"
                && fields.is_public === true
                && Number.isSafeInteger(oldId)
                && oldId > 0
                && oldEntry?.action === "delete"
                ? [String(row.id), String(oldId)]
                : [];
        }
        return [];
    }

    function reconcileCartProposalRows(rows) {
        let changed = false;
        const knownReferences = new Map();
        Object.values(cart).forEach((entry) => {
            storedProposalReferences(entry).forEach((reference) => {
                if (!knownReferences.has(reference.proposal_id) || reference.force) {
                    knownReferences.set(reference.proposal_id, reference);
                }
            });
        });

        (Array.isArray(rows) ? rows : []).forEach((row) => {
            const itemId = String(row.id);
            const entry = cart[itemId];
            if (!entry || !Array.isArray(row.proposals)) return;
            const nextReferences = {};
            row.proposals.forEach((proposal) => {
                const destinations = proposalMatchesCartEntry(row, entry, proposal);
                if (!destinations.length) return;
                const proposalId = Number(proposal.id);
                const field = proposal.proposal_kind === "lifecycle"
                    ? "lifecycle"
                    : String(proposal.field_name || "");
                if (!Number.isSafeInteger(proposalId) || proposalId < 1 || !field) return;
                const oldReference = knownReferences.get(proposalId);
                const reference = {
                    proposal_id: proposalId,
                    field,
                    force: oldReference?.force === true,
                };
                nextReferences[String(proposalId)] = reference;
                destinations.slice(1).forEach((destinationId) => {
                    const destination = cart[destinationId];
                    if (!destination || destination.action !== "delete") return;
                    const previous = JSON.stringify(destination.proposal_refs || null);
                    const refs = Object.fromEntries(
                        storedProposalReferences(destination).map((storedRef) => [
                            String(storedRef.proposal_id),
                            storedRef,
                        ])
                    );
                    refs[String(proposalId)] = reference;
                    destination.proposal_refs = refs;
                    if (previous !== JSON.stringify(destination.proposal_refs)) changed = true;
                });
            });
            const previous = JSON.stringify(entry.proposal_refs || null);
            if (Object.keys(nextReferences).length) entry.proposal_refs = nextReferences;
            else delete entry.proposal_refs;
            if (previous !== JSON.stringify(entry.proposal_refs || null)) changed = true;
        });
        return changed;
    }

    async function reconcileCartProposalReferences() {
        const itemIds = Object.keys(cart);
        if (!itemIds.length) return;
        const requestPage = async (page) => getJson(`${endpoint}/items`, {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({
                only_cart: "1",
                cart_ids: itemIds.join(","),
                proposal_filter: "all",
                quality: "all",
                page: String(page),
                per_page: "250",
            }),
        });
        let page = 1;
        let lastPage = 1;
        let changed = false;
        do {
            const result = await requestPage(page);
            changed = reconcileCartProposalRows(result.data) || changed;
            lastPage = Math.max(1, Number(result.last_page) || 1);
            page++;
        } while (page <= lastPage);
        if (changed) saveCart();
    }

    function proposalRefsPayload(strict = false) {
        const refs = new Map();
        Object.values(cart).forEach((entry) => {
            const references = storedProposalReferences(entry);
            const stored = entry?.proposal_refs;
            const storedCount = Array.isArray(stored)
                ? stored.length
                : stored && typeof stored === "object"
                    ? Object.keys(stored).length
                    : stored == null ? 0 : 1;
            if (strict && references.length !== storedCount) {
                throw new Error("El carrito contiene referencias IA antiguas o dañadas; vuelve a aceptar esas propuestas.");
            }
            references.forEach((reference) => {
                const field = reference.field;
                if (
                    strict
                    && field !== null
                    && !["category", "level", "description", "lifecycle"].includes(field)
                ) {
                    throw new Error("Una referencia IA guardada no tiene un campo válido; vuelve a aceptar la propuesta.");
                }
                const existing = refs.get(String(reference.proposal_id));
                if (strict && existing && existing.field !== field) {
                    throw new Error("El carrito contiene referencias IA incompatibles; retira y acepta de nuevo esas propuestas.");
                }
                refs.set(String(reference.proposal_id), {
                    proposal_id: reference.proposal_id,
                    ...(field ? { field } : {}),
                    force: Boolean(existing?.force || reference.force),
                });
            });
        });
        return [...refs.values()];
    }
    async function postJson(path, data) {
        return postWithCsrf(`${endpoint}/${path}`, {
            method: "POST",
            headers: { "Content-Type": "application/json", Accept: "application/json" },
            body: JSON.stringify(data),
        });
    }

    const proposalsFileInput = document.querySelector("#dexgrid-proposals-file");
    document.querySelector("#dexgrid-proposals-open").addEventListener("click", () => {
        if (!jobInFlight && !previewInFlight) proposalsFileInput.click();
    });
    proposalsFileInput.addEventListener("change", async () => {
        const file = proposalsFileInput.files?.[0];
        proposalsFileInput.value = "";
        if (!file) return;
        if (jobInFlight || previewInFlight) {
            showAlert("Espera a que termine el trabajo actual antes de importar propuestas.", "warning");
            return;
        }
        if (!file.name.toLowerCase().endsWith(".json") || file.size < 1 || file.size > 8 * 1024 * 1024) {
            showAlert("El lote debe ser .json y no superar 8 MiB.", "warning");
            return;
        }
        const formData = new FormData();
        formData.append("file", file);
        try {
            const result = await postWithCsrf(`${endpoint}/import-proposals`, {
                method: "POST",
                headers: { Accept: "application/json" },
                body: formData,
            });
            await reloadTable();
            showAlert(
                `Propuestas recibidas: ${Number(result.created || 0)} nuevas, `
                + `${Number(result.updated || 0)} actualizadas, `
                + `${Number(result.dismissed_unchanged || 0)} ya descartadas/aplicadas.`,
                "success",
            );
        } catch (error) {
            showAlert(error.message, "error");
        }
    });

    function cartContainsUntrackedChanges() {
        return Object.values(cart).some((entry) => !Object.keys(entry.proposal_refs || {}).length);
    }

    function attachProposalRef(itemId, reference, title = "", action = "update") {
        const id = String(itemId);
        const entry = cart[id] || { action, fields: {}, before: {}, title };
        if (action === "delete") {
            entry.action = "delete";
            entry.fields = {};
        } else if (entry.action !== "delete") {
            entry.action = "update";
        }
        entry.title = String(entry.title || title || "");
        entry.proposal_refs = entry.proposal_refs || {};
        entry.proposal_refs[String(reference.proposal_id)] = reference;
        cart[id] = entry;
    }

    function queueProposal(row, proposal, options = {}) {
        if (jobInFlight || previewInFlight) return false;
        reconcileCartProposalRows([row]);
        if (cartContainsUntrackedChanges()) {
            showAlert("Aplica o limpia primero los cambios manuales del carrito.", "warning");
            return false;
        }
        let force = false;
        if (proposal.stale || proposal.manual_override) {
            if (!options.allowForce) return false;
            const reason = proposal.stale
                ? "La propuesta está desactualizada."
                : "Existe una curación manual previa.";
            force = window.confirm(`${reason} ¿Confirmas aceptar esta propuesta individualmente de todos modos?`);
            if (!force) return false;
        }
        const queuedReferences = proposalRefsPayload();
        if (
            (force || queuedReferences.some((reference) => reference.force))
            && queuedReferences.some((reference) => reference.proposal_id !== Number(proposal.id))
        ) {
            showAlert("Una propuesta forzada debe aplicarse individualmente; limpia primero las demás propuestas del carrito.", "warning");
            return false;
        }
        const proposalRef = {
            proposal_id: Number(proposal.id),
            field: String(proposal.field_name),
            force,
        };
        const itemId = String(row.id);
        const action = String(proposal.proposed_value);
        if (proposal.proposal_kind === "field") {
            if (JSON.stringify(currentValue(row, proposal.field_name)) === JSON.stringify(
                normalizeValue(proposal.field_name, proposal.proposed_value)
            )) {
                showAlert("El valor propuesto ya coincide con el curso.", "info");
                return false;
            }
            if (cart[itemId]?.action === "delete") {
                showAlert("Quita primero la lápida del carrito para aceptar un campo.", "warning");
                return false;
            }
            setField(row, proposal.field_name, proposal.proposed_value, proposalRef, { save: false, update: false });
        } else if (action === "publish_ready" || action === "unpublish_expired") {
            const visibility = action === "publish_ready";
            if (Boolean(row.is_public) === visibility) {
                showAlert("La visibilidad ya coincide con la acción propuesta.", "info");
                return false;
            }
            if (cart[itemId]?.action === "delete") {
                showAlert("Quita primero la lápida del carrito para cambiar la visibilidad.", "warning");
                return false;
            }
            setField(row, "is_public", visibility, proposalRef, { save: false, update: false });
        } else if (action === "tombstone_closed") {
            if (cart[itemId] && (
                cart[itemId].action !== "update"
                || Object.keys(cart[itemId].fields || {}).some((field) => field !== "is_public")
                || (cart[itemId].lifecycle_action && cart[itemId].lifecycle_action !== "tombstone_closed")
            )) {
                showAlert("La lápida no se puede combinar con otros cambios del mismo curso.", "warning");
                return false;
            }
            cart[itemId] = {
                action: "update",
                fields: { is_public: false },
                before: { is_public: Boolean(row.is_public) },
                title: String(row.title || ""),
                lifecycle_action: "tombstone_closed",
                proposal_refs: { [String(proposal.id)]: proposalRef },
            };
        } else if (action === "replace_retired_cohort") {
            const oldId = Number(proposal.analysis_context?.replaces_item_id);
            if (!Number.isInteger(oldId) || oldId < 1 || String(oldId) === itemId) {
                showAlert("La propuesta de reemplazo no tiene un ID anterior válido.", "error");
                return false;
            }
            if (cart[String(oldId)] && cart[String(oldId)].action !== "delete") {
                showAlert("El curso anterior ya tiene otros cambios en el carrito.", "warning");
                return false;
            }
            if (
                Object.keys(cart[String(oldId)]?.proposal_refs || {})
                    .some((proposalId) => proposalId !== String(proposal.id))
            ) {
                showAlert("El curso anterior ya participa en otra propuesta de ciclo de vida.", "warning");
                return false;
            }
            if (Boolean(row.is_public)) {
                showAlert("La ficha de reemplazo ya está publicada.", "info");
                return false;
            }
            setField(row, "is_public", true, proposalRef, { save: false, update: false });
            attachProposalRef(oldId, proposalRef, "", "delete");
        } else {
            showAlert("Acción de ciclo de vida no admitida.", "error");
            return false;
        }
        if (options.refresh !== false) {
            saveCart();
            reloadTable();
        }
        return true;
    }

    async function dismissProposals(proposalIds, tabulatorRow = null) {
        const ids = [...new Set(proposalIds.map(Number).filter((id) => Number.isInteger(id) && id > 0))];
        if (!ids.length || jobInFlight || previewInFlight) return;
        try {
            const result = await postJson("proposal-dismiss", { proposal_ids: ids });
            await reloadTable();
            requestAnimationFrame(() => {
                if (tabulatorRow?.getElement().isConnected) tabulatorRow.normalizeHeight();
            });
            showAlert(`${Number(result.dismissed || 0)} propuesta(s) descartada(s).`, "success");
        } catch (error) {
            showAlert(error.message, "error");
        }
    }

    async function undoProposal(proposal) {
        if (jobInFlight || !window.confirm(
            "Se deshará el lote nativo de DexGrid que aplicó esta propuesta. ¿Continuar?"
        )) return;
        setJobBusy(true);
        try {
            const queued = await postJson("proposal-undo", { proposal_id: Number(proposal.id) });
            const result = await pollJob(queued.job_id);
            if (result?.status !== "complete") {
                throw new Error("El rollback fue parcial; revisa el historial de DexGrid.");
            }
            await postJson("proposal-complete", {
                mode: "undo",
                job_id: queued.job_id,
                proposal_id: Number(proposal.id),
            });
            setJobBusy(false);
            await reloadTable();
            showAlert("Último lote aplicado deshecho por el rollback nativo de DexGrid.", "success");
        } catch (error) {
            const active = await connectToActiveJob();
            if (active === false) setJobBusy(false);
            showAlert(error.message, "error");
        }
    }

    function selectedProposalRows() {
        return table.getSelectedRows().map((tabulatorRow) => tabulatorRow.getData());
    }

    function updateProposalBulkActions(selectedRows = table.getSelectedRows()) {
        const selectedData = selectedRows.map((row) => row.getData());
        const actions = document.querySelector("#dexgrid-ai-bulk-actions");
        actions.hidden = selectedData.length === 0;
        document.querySelector("#dexgrid-ai-selected-count").textContent =
            `${selectedData.length} seleccionados · IA:`;
        const pending = selectedData.flatMap((row) =>
            (Array.isArray(row.proposals) ? row.proposals : [])
                .filter((proposal) => proposal.status === "pending")
        );
        const blocked = jobInFlight || previewInFlight || selectedData.length === 0;
        const enabled = {
            "#dexgrid-ai-accept-fields": pending.some((proposal) => proposal.proposal_kind === "field"),
            "#dexgrid-ai-publish": pending.some((proposal) =>
                proposal.proposal_kind === "lifecycle" && proposal.proposed_value === "publish_ready"
            ),
            "#dexgrid-ai-tombstone": pending.some((proposal) =>
                proposal.proposal_kind === "lifecycle" && proposal.proposed_value === "tombstone_closed"
            ),
            "#dexgrid-ai-dismiss": pending.length > 0,
        };
        Object.entries(enabled).forEach(([selector, hasApplicableProposal]) => {
            document.querySelector(selector).disabled = blocked || !hasApplicableProposal;
        });
    }

    document.querySelector("#dexgrid-ai-accept-fields").addEventListener("click", () => {
        let queued = 0;
        let skipped = 0;
        for (const row of selectedProposalRows()) {
            for (const proposal of row.proposals || []) {
                if (proposal.status !== "pending" || proposal.proposal_kind !== "field") continue;
                if (proposal.stale || proposal.manual_override) {
                    skipped++;
                    continue;
                }
                if (queueProposal(row, proposal, { allowForce: false, refresh: false })) queued++;
            }
        }
        if (queued) {
            saveCart();
            reloadTable();
        }
        showAlert(`${queued} propuesta(s) de campo añadida(s) al carrito; ${skipped} excluida(s) por stale/curación manual.`, skipped ? "warning" : "success");
    });

    document.querySelector("#dexgrid-ai-publish").addEventListener("click", () => {
        let queued = 0;
        let skipped = 0;
        for (const row of selectedProposalRows()) {
            for (const proposal of row.proposals || []) {
                if (
                    proposal.status !== "pending" || proposal.proposal_kind !== "lifecycle"
                    || proposal.proposed_value !== "publish_ready" || row.is_public
                ) continue;
                if (proposal.stale || proposal.manual_override) {
                    skipped++;
                    continue;
                }
                if (queueProposal(row, proposal, { allowForce: false, refresh: false })) queued++;
            }
        }
        if (queued) {
            saveCart();
            reloadTable();
        }
        showAlert(`${queued} borrador(es) añadido(s) para publicar; ${skipped} excluido(s) por stale/curación manual.`, skipped ? "warning" : "success");
    });

    document.querySelector("#dexgrid-ai-tombstone").addEventListener("click", () => {
        let queued = 0;
        let skipped = 0;
        for (const row of selectedProposalRows()) {
            for (const proposal of row.proposals || []) {
                if (
                    proposal.status !== "pending" || proposal.proposal_kind !== "lifecycle"
                    || proposal.proposed_value !== "tombstone_closed"
                ) continue;
                if (proposal.stale || proposal.manual_override) {
                    skipped++;
                    continue;
                }
                if (queueProposal(row, proposal, { allowForce: false, refresh: false })) queued++;
            }
        }
        if (queued) {
            saveCart();
            reloadTable();
        }
        showAlert(`${queued} lápida(s) añadida(s) al carrito; ${skipped} excluida(s) por stale/curación manual.`, skipped ? "warning" : "success");
    });

    document.querySelector("#dexgrid-ai-dismiss").addEventListener("click", () => {
        const ids = selectedProposalRows().flatMap((row) =>
            (row.proposals || [])
                .filter((proposal) => proposal.status === "pending")
                .map((proposal) => proposal.id)
        );
        dismissProposals(ids);
    });

    function setJobBusy(busy) {
        jobInFlight = busy;
        renderCartBar();
        document.querySelector("#dexgrid-proposals-open").disabled = busy || previewInFlight;
        document.querySelector("#dexgrid-loader-open").disabled = busy;
        document.querySelector("#dexgrid-loader-analyze").disabled = busy;
        updateProposalBulkActions();
        document.querySelectorAll(".dexgrid-proposal-actions button").forEach((button) => {
            button.disabled = busy || previewInFlight;
        });
        updateLoaderCount();
        const apply = document.querySelector("#dexgrid-apply");
        apply.disabled = busy || !lastPreview || lastPreview.errors > 0 || lastPreview.changed === 0;
    }

    function previewItemRows(item) {
        const title = cart[String(item.item_id)]?.title
            || serverRows.get(String(item.item_id))?.title
            || "(título no cargado)";
        const diffs = (item.diff || []).map((diff) =>
            `<tr class="${item.action === "delete" ? "dexgrid-delete" : ""}"><td><strong>${escapeHtml(item.item_id)}</strong><span class="dexgrid-course-title">${escapeHtml(title)}</span></td><td>${escapeHtml(fieldLabels[diff.field] || diff.field)}</td><td>${escapeHtml(humanValue(diff.field, diff.before))}</td><td>${escapeHtml(humanValue(diff.field, diff.after))}</td></tr>`
        ).join("");
        const errors = (item.errors || []).map((error) =>
            `<tr class="dexgrid-error"><td><strong>${escapeHtml(item.item_id)}</strong><span class="dexgrid-course-title">${escapeHtml(title)}</span></td><td>Error</td><td colspan="2">${escapeHtml(error)}</td></tr>`
        ).join("");
        return diffs + errors;
    }

    async function runDryRun() {
        if (jobInFlight || !Object.keys(cart).length) return;
        if (Object.keys(cart).length > 3217) return showAlert("El lote máximo es de 3.217 cursos.");
        const dialog = document.querySelector("#dexgrid-dry-dialog");
        const content = document.querySelector("#dexgrid-dry-content");
        const apply = document.querySelector("#dexgrid-apply");
        const progress = document.querySelector("#dexgrid-progress");
        const progressLabel = document.querySelector("#dexgrid-progress-label");
        const dryRunButton = document.querySelector("#dexgrid-dry-run");
        previewInFlight = true;
        updateProposalBulkActions();
        lastPreview = null;
        refreshProposalCards();
        progress.hidden = true;
        progress.value = 0;
        progressLabel.textContent = "";
        content.textContent = "Validando cambios…";
        apply.disabled = true;
        apply.textContent = "Confirmar y aplicar lote";
        dryRunButton.textContent = "Simulando…";
        dialog.showModal();
        try {
            lastPreview = await postJson("dry-run", {
                changes: changesPayload(),
                proposal_refs: proposalRefsPayload(true),
            });
            const priorityItems = lastPreview.items.filter((item) =>
                item.action === "delete" || item.lifecycle_action === "tombstone_closed" || (item.errors || []).length
            );
            const changedItems = lastPreview.items.filter((item) =>
                item.action !== "delete" && item.lifecycle_action !== "tombstone_closed"
                && !(item.errors || []).length && (item.diff || []).length
            );
            const initialItems = changedItems.slice(0, 100);
            const remainingItems = changedItems.slice(100);
            const rows = [
                ...priorityItems.map(previewItemRows),
                ...initialItems.map(previewItemRows),
            ].join("");
            content.innerHTML = `<p>${lastPreview.changed} con cambios · ${lastPreview.errors} errores · ${lastPreview.deletions} eliminaciones</p><table class="dexgrid-diff"><thead><tr><th>Curso</th><th>Campo</th><th>Antes</th><th>Después</th></tr></thead><tbody>${rows}</tbody></table>`;
            if (remainingItems.length) {
                const more = document.createElement("button");
                more.type = "button";
                more.className = "button dexgrid-show-more";
                more.textContent = `Mostrar los ${remainingItems.length} restantes`;
                more.addEventListener("click", () => {
                    content.querySelector(".dexgrid-diff tbody").insertAdjacentHTML(
                        "beforeend",
                        remainingItems.map(previewItemRows).join("")
                    );
                    more.remove();
                }, { once: true });
                content.append(more);
            }
            apply.disabled = lastPreview.errors > 0 || lastPreview.changed === 0;
        } catch (error) {
            content.textContent = `Error de validación: ${error.message}`;
        } finally {
            previewInFlight = false;
            refreshProposalCards();
            updateProposalBulkActions();
            dryRunButton.textContent = "Simular (Dry-run)";
            renderCartBar();
        }
    }
    document.querySelector("#dexgrid-dry-run").addEventListener("click", runDryRun);

    function etaLabel(processed, total, startedAt) {
        if (total <= 0) return "esperando el primer estado";
        if (processed <= 0) return "estimación calculándose";
        const elapsed = Math.max(1, (Date.now() - startedAt) / 1000);
        const seconds = Math.max(0, Math.ceil((total - processed) / (processed / elapsed)));
        const minutes = Math.floor(seconds / 60);
        const remainder = seconds % 60;
        return `estimado ${minutes ? `${minutes} min ` : ""}${remainder} s`;
    }

    const jobStatusLabel = (status) => ({
        queued: "En cola",
        running: "En curso",
        done: "Completado",
        failed: "Error",
        error: "Error",
    }[status] || "En curso");

    async function pollJob(jobId, onProgress = null, showGlobalProgress = true) {
        const progress = document.querySelector("#dexgrid-progress");
        const label = document.querySelector("#dexgrid-progress-label");
        const startedAt = Date.now();
        if (showGlobalProgress) progress.hidden = false;
        while (true) {
            const job = await getJson(`${endpoint}/job-status?id=${encodeURIComponent(jobId)}`);
            const state = job.progress || {};
            const total = Number(state.total || 0);
            const processed = Number(state.processed || 0);
            if (showGlobalProgress) {
                progress.value = total ? (processed / total) * 100 : 0;
                progress.max = 100;
                const percent = total ? Math.floor((processed / total) * 100) : 0;
                label.textContent = `${processed} / ${total} procesados · ${percent}% · ${jobStatusLabel(job.status)} · ${etaLabel(processed, total, startedAt)}`;
            }
            if (onProgress) onProgress(job, processed, total);
            if (job.status === "done") return job.result;
            if (job.status === "failed" || job.status === "error") {
                throw new Error(job.error || "El lote falló.");
            }
            await new Promise((resolve) => setTimeout(resolve, 900));
        }
    }

    async function connectToActiveJob(initialJob = undefined) {
        let result;
        if (typeof initialJob === "undefined") {
            try {
                result = await getJson(`${endpoint}/active-job`);
            } catch (error) {
                showAlert(`No se pudo comprobar si hay un lote en curso: ${error.message}`, "error");
                return null;
            }
        } else {
            result = { job: initialJob };
        }
        const job = result.job;
        if (!job || !["queued", "running"].includes(job.status)) return false;

        const bar = document.querySelector("#dexgrid-active-job");
        const progress = document.querySelector("#dexgrid-active-progress");
        const label = document.querySelector("#dexgrid-active-progress-label");
        const reconnectStarted = Date.now();
        bar.hidden = false;
        label.textContent = `Reconectando al lote ${job.job_id.slice(0, 8)}…`;
        setJobBusy(true);
        try {
            const completed = await pollJob(job.job_id, (current, processed, total) => {
                const percent = total ? Math.floor((processed / total) * 100) : 0;
                progress.max = 100;
                progress.value = percent;
                label.textContent = `${processed} / ${total} procesados · ${percent}% · ${jobStatusLabel(current.status)} · ${etaLabel(processed, total, reconnectStarted)}`;
            }, false);
            setJobBusy(false);
            bar.hidden = true;
            await reloadTable();
            showAlert(
                job.type === "dexgrid_rollback"
                    ? "El rollback en curso finalizó."
                    : `Lote finalizado: ${Number(completed?.applied || 0)} cursos aplicados.`,
                "success",
            );
            return true;
        } catch (error) {
            let stillActive = null;
            try {
                stillActive = (await getJson(`${endpoint}/active-job`)).job;
            } catch {
                label.textContent = "Seguimiento interrumpido; no envíes otro lote. Recarga para reconectar.";
                showAlert(error.message, "error");
                return null;
            }
            if (!stillActive) {
                setJobBusy(false);
                bar.hidden = true;
            } else {
                label.textContent = "Seguimiento interrumpido; no envíes otro lote. Recarga para reconectar.";
            }
            showAlert(error.message, "error");
            return Boolean(stillActive);
        }
    }

    document.querySelector("#dexgrid-apply").addEventListener("click", async (event) => {
        if (!lastPreview || event.currentTarget.disabled) return;
        const button = event.currentTarget;
        button.disabled = true;
        button.textContent = "Aplicando lote…";
        setJobBusy(true);
        try {
            await reconcileCartProposalReferences();
            const submittedChanges = changesPayload();
            const submittedProposalRefs = proposalRefsPayload(true);
            const queued = await postJson("apply", {
                changes: submittedChanges,
                proposal_refs: submittedProposalRefs,
                preview_hash: lastPreview.preview_hash,
                request_id: requestId(),
            });
            const result = await pollJob(queued.job_id);
            const errors = Array.isArray(result.errors) ? result.errors.length : 0;
            const failedIds = new Set(
                (result.errors || []).map((item) => String(item.item_id))
            );
            let proposalSyncError = "";
            if (submittedProposalRefs.length) {
                try {
                    const completion = await postJson("proposal-complete", {
                        mode: "apply",
                        job_id: queued.job_id,
                        proposal_refs: submittedProposalRefs,
                    });
                    if (Number(completion.applied) !== submittedProposalRefs.length) {
                        proposalSyncError =
                            `Solo se conciliaron ${Number(completion.applied || 0)} de `
                            + `${submittedProposalRefs.length} propuestas; revisa los cursos con error.`;
                    }
                } catch (error) {
                    proposalSyncError = error.message;
                }
            }
            submittedChanges.forEach((change) => {
                const id = String(change.item_id);
                if (!failedIds.has(id)) delete cart[id];
            });
            setJobBusy(false);
            saveCart();
            await reloadTable();
            document.querySelector("#dexgrid-dry-dialog").close();
            showAlert(
                `Lote completado: ${result.applied} aplicados; ${errors} errores.`
                + (proposalSyncError ? ` La aplicación terminó, pero no se pudo actualizar el estado de propuestas: ${proposalSyncError}` : ""),
                errors || proposalSyncError ? "warning" : "success",
            );
        } catch (error) {
            button.textContent = "Confirmar y aplicar lote";
            const active = await connectToActiveJob();
            if (active === false) {
                setJobBusy(false);
                showAlert(error.message, "error");
            }
            if (active === null) showAlert(error.message, "error");
        } finally {
            if (document.querySelector("#dexgrid-dry-dialog").open && lastPreview && !jobInFlight) {
                button.disabled = lastPreview.errors > 0 || lastPreview.changed === 0;
            }
        }
    });

    function batchSummary(batch) {
        const summary = batch.summary || {};
        const errors = Array.isArray(summary.errors) ? summary.errors.length : Number(summary.errors || 0);
        const applied = Number(batch.applied ?? summary.applied ?? 0);
        const unchanged = Math.max(0, Number(batch.total || 0) - applied - errors);
        const changes = (batch.changes || []).filter((change) => change.applied);
        const touched = changes.slice(0, 4).map((change) => {
            const fields = change.action === "delete"
                ? ["Eliminación"]
                : (change.fields || []).map((field) => fieldLabels[field] || field);
            return `${change.item_id} (${fields.join(", ") || "cambios"})`;
        });
        const more = changes.length > touched.length ? ` · +${changes.length - touched.length} cursos` : "";
        const appliedLabel = applied === 1 ? "aplicado" : "aplicados";
        const errorLabel = errors === 1 ? "error" : "errores";
        return `${applied} ${appliedLabel} · ${unchanged} sin cambios · ${errors} ${errorLabel}`
            + (touched.length ? ` · ${touched.join(" · ")}${more}` : "");
    }

    let selectedRollback = null;
    const rollbackConfirm = document.querySelector("#dexgrid-rollback-confirm");
    const rollbackMessage = document.querySelector("#dexgrid-rollback-confirm-message");
    const rollbackProgress = document.querySelector("#dexgrid-rollback-progress");
    const rollbackProgressLabel = document.querySelector("#dexgrid-rollback-progress-label");
    const rollbackConfirmButton = document.querySelector("#dexgrid-rollback-confirm-button");
    const rollbackCancelButton = document.querySelector("#dexgrid-rollback-cancel");

    function clearRollbackConfirmation() {
        selectedRollback = null;
        rollbackConfirm.hidden = true;
        rollbackProgress.hidden = true;
        rollbackProgress.value = 0;
        rollbackProgressLabel.textContent = "";
        rollbackConfirmButton.disabled = false;
        rollbackCancelButton.disabled = false;
    }

    rollbackCancelButton.addEventListener("click", () => {
        if (selectedRollback?.button) selectedRollback.button.disabled = false;
        clearRollbackConfirmation();
    });

    rollbackConfirmButton.addEventListener("click", async () => {
        if (!selectedRollback || rollbackConfirmButton.disabled || jobInFlight) return;
        const selected = selectedRollback;
        rollbackConfirmButton.disabled = true;
        rollbackCancelButton.disabled = true;
        selected.button.disabled = true;
        rollbackProgress.hidden = false;
        rollbackProgress.value = 0;
        rollbackProgressLabel.textContent =
            `Revirtiendo: 0 / ${selected.total} cursos (0 %) · En cola`;
        setJobBusy(true);
        try {
            const queued = await postJson("rollback", {
                batch_id: selected.batchId,
                force: false,
                request_id: requestId(),
            });
            const result = await pollJob(queued.job_id, (job, processed, total) => {
                const visibleTotal = total || selected.total;
                const percent = visibleTotal ? Math.floor((processed / visibleTotal) * 100) : 0;
                rollbackProgress.max = 100;
                rollbackProgress.value = percent;
                rollbackProgressLabel.textContent =
                    `Revirtiendo: ${processed} / ${visibleTotal} cursos (${percent} %) · ${jobStatusLabel(job.status)}`;
            }, false);
            setJobBusy(false);
            await reloadTable();
            clearRollbackConfirmation();
            await loadBatches();
            const complete = result.status === "complete";
            showAlert(
                complete ? "Rollback completado. El lote figura como revertido." : "Rollback parcial; revisa los conflictos en el historial.",
                complete ? "success" : "warning",
            );
        } catch (error) {
            const active = await connectToActiveJob();
            if (active === false) {
                setJobBusy(false);
                selected.button.disabled = false;
                rollbackConfirmButton.disabled = false;
                rollbackCancelButton.disabled = false;
                rollbackProgressLabel.textContent = "No se pudo completar el rollback.";
            } else {
                rollbackProgressLabel.textContent =
                    "Lote en curso; seguimiento reconectado o pendiente.";
            }
            showAlert(error.message, "error");
        }
    });

    async function loadBatches() {
        const container = document.querySelector("#dexgrid-history-content");
        container.textContent = "Cargando lotes…";
        const dialog = document.querySelector("#dexgrid-history-dialog");
        if (!dialog.open) dialog.showModal();
        clearRollbackConfirmation();
        try {
            const result = await getJson(`${endpoint}/batches`);
            container.innerHTML = `<table class="dexgrid-diff"><thead><tr><th>Fecha</th><th>Usuario</th><th>Cursos</th><th>Resumen</th><th>Estado</th><th>Acción</th></tr></thead><tbody>${result.batches.map((batch) => {
                const reverted = batch.rollback?.status === "complete";
                const applied = Number(batch.applied || 0);
                const state = reverted
                    ? '<span class="dexgrid-reverted">Revertido</span>'
                    : applied
                        ? '<span class="dexgrid-applied">Aplicado</span>'
                        : '<span class="dexgrid-muted">Sin cambios</span>';
                const date = new Date(batch.created_at * 1000).toLocaleString(
                    "es-ES",
                    { dateStyle: "short", timeStyle: "medium" },
                );
                return `<tr><td>${escapeHtml(date)}</td><td>${escapeHtml(batch.actor || "—")}</td><td>${escapeHtml(batch.applied)} / ${escapeHtml(batch.total)}</td><td>${escapeHtml(batchSummary(batch))}</td><td>${state}</td><td><button type="button" data-rollback="${escapeHtml(batch.batch_id)}" data-total="${applied}" ${reverted || !applied ? "disabled" : ""}>${reverted ? "Revertido" : "Revertir lote"}</button></td></tr>`;
            }).join("")}</tbody></table>`;
            document.querySelectorAll("[data-rollback]").forEach((button) => button.addEventListener("click", () => {
                if (jobInFlight) return;
                selectedRollback = {
                    batchId: button.dataset.rollback,
                    total: Number(button.dataset.total) || 0,
                    button,
                };
                rollbackMessage.textContent =
                    `¿Revertir el lote seleccionado (${selectedRollback.total} cursos)? Se restaurarán solo los campos editados en ese lote.`;
                rollbackProgress.hidden = true;
                rollbackProgressLabel.textContent = "";
                rollbackConfirm.hidden = false;
            }));
        } catch (error) {
            container.textContent = `No se pudo cargar el historial: ${error.message}`;
        }
    }

    document.querySelector("#dexgrid-history-open").addEventListener("click", loadBatches);

    connectToActiveJob(bootstrap.activeJob);

    renderCartBar();
})();
