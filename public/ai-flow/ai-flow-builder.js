/*!
 * AI Flow Builder 1.2 - a reusable visual editor for step-by-step flows with branches
 * (DS AXIS). No dependencies. Uses Bootstrap 5 class names for form controls and buttons
 * (it does not need Bootstrap's JavaScript). Styles: ai-flow-builder.css (same folder).
 *
 * Nothing in this file knows about any one module. The page tells it which kinds of
 * steps exist, what each one looks like and which settings it has. Used by
 * Lead Finder > Flows (app/Modules/OutreachEngine/Resources/Views/ai-flow-edit.blade.php)
 * and LinkedIn > Flows (resources/views/linkedin/flow-edit.blade.php).
 *
 * Motion (1.1): steps, links and path labels fade in top to bottom on the first draw, and
 * after that only what is new; when a step is added, moved or removed the others glide to
 * their place; the numbers on the steps count up when they first show or change; while
 * the flow is live (1.2) glowing comets run down the connectors row by row, the arrowheads
 * pulse as they land, a light runs out along the bar over the paths and steps with people
 * at them now glow softly; each line is shaded from the colour of the step above to the
 * step below, and the steps sit further apart. Redrawing (setFlow, setStats,
 * setProblems, a check) never replays an entrance. All of it is off when the browser asks
 * for reduced motion.
 *
 * Numbers that open (1.4.0): a page that passes statOpen / onStat makes the numbers on a step
 * ("12 sent", "3 replied") and on a path label ("Replied 4") buttons that open what they count
 * (a list of those emails, the replies, ...); clicking one does not open the step's editor.
 *
 * A field the page draws itself (1.5.0): type 'custom' with render(o) (see FIELD below), e.g. a
 * picker of photos with uploads; it keeps what it picks in o.data like any other field.
 *
 * ------------------------------------------------------------------------------------
 * FLOW JSON (version 1) - what getFlow() returns and setFlow() / options.flow take
 * ------------------------------------------------------------------------------------
 *
 *   { "version": 1, "steps": [ Step, Step, ... ] }          // the top "lane"
 *
 *   Step = { "id": "s1",              // [A-Za-z0-9_-]{1,40}, unique in the flow
 *            "kind": "send",          // a key of options.kinds
 *            "data": { ... },         // the kind's own settings (its fields write here)
 *            "branches": [            // only for kinds that branch
 *               { "key": "replied", "label": "Replied", "steps": [ Step, ... ] },
 *               ...
 *            ] }
 *
 *   Rules the builder keeps: a step that branches, and a "terminal" step (End, Go to), is
 *   always the LAST step of its lane. A lane that runs out of steps means "the flow ends
 *   here" for whoever reaches it. Branch keys/labels come from the kind (see branches).
 *   The add menu offers terminal kinds at the end of a lane; at the "+" just before a
 *   lane's last step, when that step is terminal, they take its place; elsewhere they are
 *   listed greyed out with a hint (1.3.0).
 *   Steps are numbered top to bottom, each branch fully before the next ("Step 7").
 *
 * ------------------------------------------------------------------------------------
 * USE
 * ------------------------------------------------------------------------------------
 *
 *   <link rel="stylesheet" href="/ai-flow/ai-flow-builder.css">
 *   <script src="/ai-flow/ai-flow-builder.js"></script>
 *
 *   var builder = AiFlowBuilder.create(document.getElementById('flow'), {
 *       kinds:    { start: {...}, send: {...}, ... },   // REQUIRED, see KIND below
 *       flow:     { version: 1, steps: [...] },         // the saved flow
 *       stats:    { nodes: { s2: { text: '12 passed · 3 here', branches: { replied: 4 } } } },
 *                                                       // text: parts split on " · ", each a chip;
 *                                                       // a chip's first whole number counts up
 *       statsLive: /^\s*[\d,]+\s+here\b/i,              // optional: chips that mean "people at this
 *                                                       // step now" (a dot, pulsing while live)
 *       statOpen: function (info, builder) {            // optional (1.4.0): may this number open
 *           return 'See the emails sent' or null;       // something? Its title, or null. info =
 *       },                                              // {nodeId, kind, words: 'sent', count} for a
 *                                                       // chip, {nodeId, kind, branch, label, count}
 *                                                       // for a path label; only counts above 0 ask
 *       onStat:   function (info, builder) {},          // a number that may open was clicked
 *       live:     true,                                 // optional: the flow is running (flowing
 *                                                       // connectors); setLive() changes it
 *       context:  { anything: 'the kinds need' },        // passed to every kind callback
 *       readOnly: false,
 *       height:   'calc(100vh - 300px)',                // canvas height (CSS)
 *       validate: function (flow, builder) {            // optional; called ~0.7 s after each
 *           return fetch(...).then(...);                // change and by builder.validate().
 *       },                                              // Resolve { errors: [{nodeId, message}],
 *                                                       //           warnings: [{nodeId, message}] }
 *       validateDelay: 700,
 *       onChange: function (flow, builder) {},          // after every change
 *       onSave:   function (flow, builder) {            // shows a Save button (and Ctrl+S).
 *           return $.post(...);                         // Resolve to mark the flow saved; resolve
 *       },                                              // false or reject to keep it "not saved".
 *       newId:    function (kind) { return 'n' + ... }, // optional id maker
 *       texts:    { save: 'Save', ... },                // optional wording (see TEXTS below)
 *       toolbarExtra: element or [elements]             // optional, added to the toolbar's right
 *   });
 *
 * METHODS
 *   getFlow()                    deep copy of the flow JSON
 *   setFlow(flow, {keepHistory}) replace the flow (e.g. with the server's cleaned copy after save)
 *   setStats(stats)              numbers on the steps / branch heads
 *   setProblems({errors, warnings})  show problems (each {nodeId|null, message})
 *   validate()                   run the check now; Promise of {errors, warnings}
 *   isDirty() / markSaved() / setDirty(true)   "not saved yet" state (setDirty for page fields)
 *   save()                       same as the Save button
 *   undo() / redo()
 *   openNode(id) / focusNode(id) open a step's editor / scroll to it and flash it
 *   nodes()                      [{id, kind, number, title, label}] in step order
 *   nodeLabel(id)                'Step 4 · Send email: Quick question'
 *   setReadOnly(bool) / setContext(obj) / destroy()
 *   setLive(bool)                the flow is running: comets run down the connectors
 *   confirm({title, text, okText, cancelText, danger, choices:[{value,label}]})
 *                                Promise -> false, true, or the picked choice's value.
 *                                Also AiFlowBuilder.confirm(...) without a builder.
 *
 * ------------------------------------------------------------------------------------
 * KIND - one entry of options.kinds (all optional except label)
 * ------------------------------------------------------------------------------------
 *
 *   {
 *     label:   'Send email',
 *     icon:    'bx bx-envelope',          // CSS classes of an icon font (Boxicons in DS AXIS)
 *     color:   '#556ee6',
 *     group:   'Email',                   // heading in the "add a step" menu
 *     hint:    'An email from your address',  // one line in that menu
 *     addable: true,                      // false = never in the add menu (e.g. Start)
 *     fixed:   false,                     // true = cannot be deleted, moved or copied
 *     single:  false,                     // true = at most one in a flow
 *     terminal:false,                     // true = nothing after it (End, Go to)
 *     defaults: {...} or function (ctx) { return {...}; },
 *     title:   function (data, node, ctx, builder) { return 'Short title'; },
 *     summary: function (data, node, ctx, builder) { return 'One or two lines'; },
 *     branches: [{key, label}] or function (data, node, ctx, builder) { return [{key, label}]; },
 *              // having branches makes the kind branch; keys must stay stable when labels change
 *     continueBranch: 'no_reply',         // when added above other steps, they move into this branch
 *     fields:  [Field] or function (data, node, ctx, builder) { return [Field]; },
 *     validate:function (data, node, ctx, builder) { return ['an error', ...]; }  // quick local check
 *     editorNote: 'Text at the top of the editor',
 *     actions: [{ label: 'Try it', icon: 'bx bx-play', help: '...',
 *                 input: { label: 'A sample reply', placeholder: '...', rows: 3 },   // optional
 *                 showIf: function (data) { return true; },
 *                 run: function (node, inputText, builder) {
 *                     return Promise resolving to 'text' or { title, subject, text, html };
 *                 } }]
 *              // html (1.3.1): shown instead of text, e.g. an email with its links. Only
 *              // paragraphs, line breaks, lists, bold / italic and http(s) / mailto links are
 *              // kept (links open in a new tab); anything else shows as its text.
 *   }
 *
 * FIELD - one setting in a step's editor; it reads/writes node.data[key]
 *
 *   { key, type, label, help, placeholder, required, col (1-12, default 12), showIf(data, ctx, node) }
 *   type 'text' | 'textarea' (rows, max, insertTokens: ['{{name}}', ...] or [{label, value}])
 *        'number' (min, max, step, suffix)
 *        'select' (options: [{value, label}] or function (data, ctx, builder); placeholder = empty choice)
 *        'multiselect' (options; value is an array; emptyText)
 *        'checkbox' (label beside the switch)
 *        'radio' (options: [{value, label, help}])
 *        'node' (picks another step's id; filter: function (node) { return bool; })
 *        'list' (value is an array of objects; fields: [sub fields: text/textarea/select/number],
 *                itemLabel, addLabel, min, max, newItem(), keyField: 'key' -> a stable random key)
 *        'note' (text: string or function (data, ctx); tone: 'info' | 'warning')
 *        'custom' (1.5.0: render(o) draws it into o.wrap and writes o.data[key]; o has wrap, data, ctx,
 *                builder, disabled, rerender() (draws the form again), id, label and help (elements
 *                or null, for the page to put where it wants))
 */
(function (global) {
    'use strict';

    var VERSION = '1.5.0';

    // Motion timings (ms). Keep in step with ai-flow-builder.css.
    var ENTER_MS = 360;        // .afb-enter
    var ROW_MS = 60;           // first draw: each row down starts this much later
    var MAX_DELAY = 600;       // ... up to this
    var MOVE_MS = 280;         // a step gliding to its new place
    var GHOST_MS = 240;        // a removed step fading out (.afb-ghost)
    var COUNT_MS = 700;        // a number counting up
    var DRAWER_OUT_MS = 180;   // .afb-closing

    var TEXTS = {
        addStep: 'Add a step',
        addTitle: 'Add a step here',
        endOfPath: 'Ends here',
        endOfPathTitle: 'Whoever gets here leaves the flow.',
        undo: 'Undo',
        redo: 'Redo',
        zoomIn: 'Zoom in',
        zoomOut: 'Zoom out',
        fit: 'Fit to screen',
        save: 'Save',
        saving: 'Saving...',
        saved: 'All changes saved',
        unsaved: 'Not saved yet',
        errors: '{n} to fix',
        warnings: '{n} tip(s)',
        allGood: 'No problems found',
        showList: 'Show',
        hideList: 'Hide',
        step: 'Step',
        done: 'Done',
        cancel: 'Cancel',
        close: 'Close',
        remove: 'Delete',
        copy: 'Copy',
        moveUp: 'Move up',
        moveDown: 'Move down',
        removeTitle: 'Delete this step?',
        removeText: '"{label}" will be taken out of the flow.',
        removeBranchingText: '"{label}" has paths under it. What should happen to the steps in them?',
        keepPath: 'Keep the steps under "{label}" (they take its place)',
        dropAll: 'Delete them all',
        refsWarn: '{n} "Go to" step(s) point here. They will need a new step to go to.',
        branchesDropTitle: 'Remove these paths?',
        branchesDropText: 'These paths have steps that will be deleted: {list}.',
        keepEditing: 'Keep editing',
        dropChanges: 'Drop changes',
        dropChangesTitle: 'Drop your changes to this step?',
        dropChangesText: 'What you changed in this step is not kept.',
        ok: 'OK',
        running: 'Working...',
        nothingToAdd: 'Nothing can be added here.',
        swapsEnd: 'Takes the place of "{label}" here.',
        onlyAtEnd: 'Goes last on a path: add it with the + after the last step, or at an "{label}" step.',
        onlyAtEndPlain: 'Goes last on a path: add it with the + after the last step.',
        pickStep: '- Pick a step -',
        addItem: 'Add',
        stepsCount: '{n} step(s)',
        fixThis: 'Fix this',
        tip: 'Tip',
        readOnly: 'View only',
        failed: 'Something went wrong.'
    };

    var ICONS = {
        undo: 'bx bx-undo',
        redo: 'bx bx-redo',
        zoomIn: 'bx bx-zoom-in',
        zoomOut: 'bx bx-zoom-out',
        fit: 'bx bx-expand',
        save: 'bx bx-save',
        close: 'bx bx-x',
        remove: 'bx bx-trash',
        copy: 'bx bx-copy',
        up: 'bx bx-up-arrow-alt',
        down: 'bx bx-down-arrow-alt',
        error: 'bx bx-error-circle',
        warning: 'bx bx-info-circle',
        ok: 'bx bx-check-circle',
        play: 'bx bx-play'
    };

    // ==================== small helpers ====================

    function el(tag, attrs, kids) {
        var node = document.createElement(tag);
        if (attrs) {
            Object.keys(attrs).forEach(function (key) {
                var value = attrs[key];
                if (value === null || value === undefined || value === false) {
                    return;
                }
                if (key === 'class') {
                    node.className = value;
                } else if (key === 'text') {
                    node.textContent = value;
                } else if (key === 'value') {
                    node.value = value;
                } else if (key === 'checked') {
                    node.checked = !!value;
                } else if (key === 'style' && typeof value === 'object') {
                    Object.keys(value).forEach(function (prop) {
                        node.style.setProperty(prop, value[prop]);
                    });
                } else if (key.indexOf('on') === 0 && typeof value === 'function') {
                    node.addEventListener(key.slice(2), value);
                } else {
                    node.setAttribute(key, value === true ? '' : value);
                }
            });
        }
        (kids || []).forEach(function (kid) {
            if (kid === null || kid === undefined || kid === false) {
                return;
            }
            node.appendChild(typeof kid === 'string' ? document.createTextNode(kid) : kid);
        });
        return node;
    }

    var SAFE_TAGS = {P: 1, BR: 1, DIV: 1, SPAN: 1, STRONG: 1, B: 1, EM: 1, I: 1, U: 1, UL: 1, OL: 1, LI: 1, BLOCKQUOTE: 1, A: 1};
    var DROP_TAGS = {SCRIPT: 1, STYLE: 1, HEAD: 1, TITLE: 1, TEMPLATE: 1, NOSCRIPT: 1, IFRAME: 1, OBJECT: 1, SVG: 1, MATH: 1, TEXTAREA: 1, SELECT: 1};

    /**
     * A Try it result's html as safe nodes (1.3.1): parsed in an inert document (nothing
     * runs or loads), then rebuilt with SAFE_TAGS only, without attributes, except a link's
     * http(s) / mailto address. Other tags give their text; DROP_TAGS give nothing.
     */
    function safeHtml(html) {
        var out = document.createDocumentFragment();
        var parsed;
        try {
            parsed = new DOMParser().parseFromString('<!DOCTYPE html><body>' + String(html), 'text/html');
        } catch (e) {
            out.appendChild(document.createTextNode(String(html)));
            return out;
        }
        var copy = function (from, to) {
            Array.prototype.forEach.call(from.childNodes, function (n) {
                if (n.nodeType === 3) {
                    to.appendChild(document.createTextNode(n.nodeValue));
                    return;
                }
                if (n.nodeType !== 1 || DROP_TAGS[n.tagName]) {
                    return;
                }
                if (!SAFE_TAGS[n.tagName]) {
                    copy(n, to);
                    return;
                }
                var made = document.createElement(n.tagName.toLowerCase());
                if (n.tagName === 'A') {
                    var href = (n.getAttribute('href') || '').trim();
                    if (/^(https?:\/\/|mailto:)/i.test(href)) {
                        made.setAttribute('href', href);
                        made.setAttribute('target', '_blank');
                        made.setAttribute('rel', 'noopener noreferrer');
                    } else {
                        made = document.createElement('span');
                    }
                }
                copy(n, made);
                to.appendChild(made);
            });
        };
        copy(parsed.body, out);
        return out;
    }

    /** appendChild that skips null (optional label / help). */
    function put(parent, child) {
        if (child) {
            parent.appendChild(child);
        }
    }

    function icon(classes) {
        return el('i', {class: classes, 'aria-hidden': 'true'});
    }

    function fmt(text, vars) {
        return String(text).replace(/\{(\w+)\}/g, function (all, name) {
            return vars && vars[name] !== undefined ? String(vars[name]) : all;
        });
    }

    function copyOf(value) {
        return value === undefined ? undefined : JSON.parse(JSON.stringify(value));
    }

    function clip(text, max) {
        text = String(text || '').replace(/\s+/g, ' ').trim();
        return text.length > max ? text.slice(0, max - 1).trim() + '…' : text;
    }

    function callOr(fn, args, fallback) {
        if (typeof fn !== 'function') {
            return fn === undefined ? fallback : fn;
        }
        try {
            var out = fn.apply(null, args);
            return out === undefined ? fallback : out;
        } catch (e) {
            if (global.console) {
                global.console.error('AiFlowBuilder:', e);
            }
            return fallback;
        }
    }

    function randomKey(prefix) {
        return (prefix || 'n') + Math.random().toString(36).slice(2, 9);
    }

    /** The browser (or the person) asks for less motion: no entrances, glides or counting. */
    function calm() {
        return !!(global.matchMedia && global.matchMedia('(prefers-reduced-motion: reduce)').matches);
    }

    function remove(node) {
        if (node && node.parentNode) {
            node.parentNode.removeChild(node);
        }
    }

    /** A counted number as the stats text wrote it: "1,234" keeps its comma. */
    function numText(value, grouped) {
        var n = Math.round(value);
        return grouped ? n.toLocaleString('en-US') : String(n);
    }

    function isEditable(target) {
        if (!target || !target.tagName) {
            return false;
        }
        var tag = target.tagName.toLowerCase();
        return tag === 'input' || tag === 'textarea' || tag === 'select' || target.isContentEditable;
    }

    // ==================== modal (shared) ====================

    function modal(opts, texts) {
        texts = texts || TEXTS;
        opts = opts || {};

        return new Promise(function (resolve) {
            var picked = opts.choices && opts.choices.length ? String(opts.choices[0].value) : null;
            var back = el('div', {class: 'afb-modal-back'});
            var box = el('div', {class: 'afb-modal', role: 'dialog', 'aria-modal': 'true'});
            var finish;

            box.appendChild(el('h5', {class: 'afb-modal-title text-dark', text: opts.title || ''}));

            if (opts.text) {
                box.appendChild(el('p', {class: 'afb-modal-text text-dark', text: opts.text}));
            }
            if (opts.note) {
                box.appendChild(el('p', {class: 'afb-modal-note text-secondary', text: opts.note}));
            }

            if (opts.choices && opts.choices.length) {
                var name = randomKey('afbc');
                var list = el('div', {class: 'afb-modal-choices'});
                opts.choices.forEach(function (choice, i) {
                    var id = name + '_' + i;
                    var input = el('input', {type: 'radio', class: 'form-check-input', name: name, id: id, checked: i === 0});
                    input.addEventListener('change', function () {
                        picked = String(choice.value);
                    });
                    list.appendChild(el('div', {class: 'form-check mb-2'}, [
                        input,
                        el('label', {class: 'form-check-label text-dark', for: id, text: choice.label})
                    ]));
                });
                box.appendChild(list);
            }

            var cancel = el('button', {type: 'button', class: 'btn btn-light', text: opts.cancelText || texts.cancel});
            var ok = el('button', {type: 'button', class: 'btn ' + (opts.danger ? 'btn-danger' : 'btn-primary'), text: opts.okText || texts.ok});
            box.appendChild(el('div', {class: 'afb-modal-foot'}, opts.hideCancel ? [ok] : [cancel, ok]));
            back.appendChild(box);

            var onKey = function (e) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                    finish(false);
                } else if (e.key === 'Enter' && !isEditable(e.target)) {
                    e.preventDefault();
                    e.stopPropagation();
                    finish(picked !== null ? picked : true);
                }
            };

            finish = function (value) {
                document.removeEventListener('keydown', onKey, true);
                if (back.parentNode) {
                    back.parentNode.removeChild(back);
                }
                resolve(value);
            };

            cancel.addEventListener('click', function () { finish(false); });
            ok.addEventListener('click', function () { finish(picked !== null ? picked : true); });
            back.addEventListener('mousedown', function (e) {
                if (e.target === back) {
                    finish(false);
                }
            });
            document.addEventListener('keydown', onKey, true);
            document.body.appendChild(back);
            setTimeout(function () { ok.focus(); }, 0);
        });
    }

    // ==================== the builder ====================

    function Builder(host, options) {
        if (typeof host === 'string') {
            host = document.querySelector(host);
        }
        if (!host) {
            throw new Error('AiFlowBuilder: the container was not found.');
        }

        this.host = host;
        this.o = Object.assign({validateDelay: 700}, options || {});
        this.kinds = this.o.kinds || {};
        this.ctx = this.o.context || {};
        this.t = Object.assign({}, TEXTS, this.o.texts || {});
        this.icons = Object.assign({}, ICONS, this.o.icons || {});
        this.stats = this.o.stats || {nodes: {}};
        this.readOnly = !!this.o.readOnly;
        this.problems = {errors: [], warnings: []};
        this.undoStack = [];
        this.redoStack = [];
        this.zoom = 1;
        this.extraDirty = false;
        this.saving = false;
        this.problemsOpen = true;
        this.validateSeq = 0;
        this.timer = null;
        this.drawer = null;
        this.menu = null;
        this.openId = null;
        this.live = this.o.live !== false;
        this.statsLive = this.o.statsLive instanceof RegExp ? this.o.statsLive : /^\s*[\d,]+\s+here\b/i;
        // motion state: when each piece first showed (entrances survive redraws), the numbers'
        // count-up, and whether this is the first draw (top-to-bottom stagger)
        this.shownAt = {};
        this.drawn = {};
        this.countState = {};
        this.counters = [];
        this.rafId = 0;
        this.firstPaint = true;

        this.flow = this._clean(this.o.flow);
        this.savedJson = this._json();

        this._build();
        this.render();
        this._center();

        if (this.o.validate || this._hasLocalChecks()) {
            this.validate();
        }
    }

    Builder.prototype = {

        // ==================== public ====================

        getFlow: function () {
            return copyOf(this.flow);
        },

        setFlow: function (flow, opts) {
            opts = opts || {};
            this._closeMenu();
            this._closeDrawer();
            if (!opts.keepHistory) {
                this.undoStack = [];
                this.redoStack = [];
            }
            this.flow = this._clean(flow);
            this.render();
            if (opts.validate !== false) {
                this._scheduleValidate(0);
            }
        },

        setStats: function (stats) {
            this.stats = stats || {nodes: {}};
            this.render();
        },

        setProblems: function (problems) {
            this.problems = this._mergeProblems(this._localProblems(), problems);
            this.render();
            this._refreshDrawerProblems();
        },

        validate: function () {
            var self = this;
            var seq = ++this.validateSeq;
            var local = this._localProblems();
            var remote = this.o.validate ? callOr(this.o.validate, [this.getFlow(), this], null) : null;

            return Promise.resolve(remote).catch(function () { return null; }).then(function (result) {
                if (seq !== self.validateSeq) {
                    return self.problems;
                }
                self.problems = self._mergeProblems(local, result);
                self.render();
                self._refreshDrawerProblems();
                return self.problems;
            });
        },

        isDirty: function () {
            return this.extraDirty || this._json() !== this.savedJson;
        },

        setDirty: function (dirty) {
            this.extraDirty = dirty !== false;
            this._renderStatus();
        },

        markSaved: function () {
            this.savedJson = this._json();
            this.extraDirty = false;
            this._renderStatus();
        },

        save: function () {
            var self = this;
            if (!this.o.onSave || this.saving || this.readOnly) {
                return Promise.resolve(false);
            }
            if (this.drawer) {
                // Keep what is typed in an open editor.
                this._applyDraft();
                if (this.drawer) {
                    return Promise.resolve(false);
                }
            }
            this.saving = true;
            this._renderStatus();

            return Promise.resolve()
                .then(function () { return self.o.onSave(self.getFlow(), self); })
                .then(function (result) {
                    if (result !== false) {
                        self.markSaved();
                    }
                    return result !== false;
                })
                .catch(function () { return false; })
                .then(function (ok) {
                    self.saving = false;
                    self._renderStatus();
                    return ok;
                });
        },

        undo: function () {
            if (!this.undoStack.length || this.readOnly) {
                return;
            }
            this.redoStack.push(this._json());
            this.flow = JSON.parse(this.undoStack.pop());
            this._closeMenu();
            this._closeDrawer();
            this._changed();
        },

        redo: function () {
            if (!this.redoStack.length || this.readOnly) {
                return;
            }
            this.undoStack.push(this._json());
            this.flow = JSON.parse(this.redoStack.pop());
            this._closeMenu();
            this._closeDrawer();
            this._changed();
        },

        nodes: function () {
            var self = this;
            var index = this._index();
            return Object.keys(index).map(function (id) {
                return index[id];
            }).sort(function (a, b) {
                return a.number - b.number;
            }).map(function (info) {
                return {
                    id: info.node.id,
                    kind: info.node.kind,
                    number: info.number,
                    title: self._title(info.node),
                    label: self.nodeLabel(info.node.id)
                };
            });
        },

        nodeLabel: function (id) {
            var info = this._index()[id];
            if (!info) {
                return '';
            }
            var kind = this._kind(info.node.kind);
            var title = this._title(info.node);
            return this.t.step + ' ' + info.number + ' · ' + kind.label + (title && title !== kind.label ? ': ' + clip(title, 50) : '');
        },

        openNode: function (id) {
            var info = this._index()[id];
            if (!info) {
                return;
            }
            this._closeMenu();
            this._closeDrawer();
            this._openDrawer(info.node);
        },

        focusNode: function (id) {
            var card = this._cardEl(id);
            if (!card) {
                return;
            }
            card.scrollIntoView({block: 'center', inline: 'center', behavior: 'smooth'});
            card.classList.remove('afb-flash');
            void card.offsetWidth;
            card.classList.add('afb-flash');
        },

        setReadOnly: function (readOnly) {
            this.readOnly = !!readOnly;
            this.root.classList.toggle('afb-readonly', this.readOnly);
            this._closeMenu();
            this._closeDrawer();
            this._buildToolbar();
            this.render();
        },

        setContext: function (ctx) {
            this.ctx = Object.assign({}, this.ctx, ctx || {});
            this.render();
        },

        setLive: function (live) {
            this.live = !!live;
            this._beat();
            this.root.classList.toggle('afb-live', this.live);
        },

        confirm: function (opts) {
            return modal(opts, this.t);
        },

        destroy: function () {
            if (this.rafId && global.cancelAnimationFrame) {
                global.cancelAnimationFrame(this.rafId);
            }
            this.rafId = 0;
            this.counters = [];
            this._closeMenu();
            this._closeDrawer();
            document.removeEventListener('keydown', this._onKeyBound);
            window.removeEventListener('resize', this._onResizeBound);
            this.host.innerHTML = '';
        },

        // ==================== flow data ====================

        _json: function () {
            return JSON.stringify(this.flow);
        },

        _kind: function (key) {
            return this.kinds[key] || {label: key};
        },

        _isBranching: function (key) {
            return !!this._kind(key).branches;
        },

        _isTerminal: function (key) {
            return !!this._kind(key).terminal;
        },

        _defaults: function (key) {
            var kind = this._kind(key);
            return copyOf(callOr(kind.defaults, [this.ctx], {})) || {};
        },

        _branchDefs: function (node) {
            var kind = this._kind(node.kind);
            var defs = callOr(kind.branches, [node.data || {}, node, this.ctx, this], []);
            return (Array.isArray(defs) ? defs : []).filter(function (d) {
                return d && d.key !== undefined && d.key !== null && d.key !== '';
            }).map(function (d) {
                return {key: String(d.key), label: String(d.label || d.key)};
            });
        },

        _reconcile: function (node, existing) {
            var byKey = {};
            (existing || []).forEach(function (branch) {
                if (branch && branch.key !== undefined) {
                    byKey[String(branch.key)] = branch;
                }
            });
            return this._branchDefs(node).map(function (def) {
                return {key: def.key, label: def.label, steps: (byKey[def.key] && byKey[def.key].steps) || []};
            });
        },

        _newId: function (kind) {
            var index = this._index ? this._index() : {};
            var id;
            do {
                id = this.o.newId ? String(this.o.newId(kind)) : randomKey('n');
            } while (index[id]);
            return id;
        },

        _newNode: function (kind) {
            var node = {id: this._newId(kind), kind: kind, data: this._defaults(kind)};
            if (this._isBranching(kind)) {
                node.branches = this._reconcile(node, []);
            }
            return node;
        },

        /** A clean copy: known kinds only, unique ids, data with defaults, branches as the kind says. */
        _clean: function (flow) {
            var self = this;
            var source = flow && typeof flow === 'object' ? copyOf(flow) : {};
            var seen = {};

            var lane = function (steps) {
                var out = [];
                (Array.isArray(steps) ? steps : []).forEach(function (step) {
                    if (!step || !self.kinds[step.kind]) {
                        return;
                    }
                    var id = String(step.id || '');
                    if (!/^[A-Za-z0-9_-]{1,40}$/.test(id) || seen[id]) {
                        do {
                            id = randomKey('n');
                        } while (seen[id]);
                    }
                    seen[id] = true;

                    var node = {
                        id: id,
                        kind: step.kind,
                        data: Object.assign(self._defaults(step.kind), step.data && typeof step.data === 'object' ? step.data : {})
                    };

                    if (self._isBranching(step.kind)) {
                        node.branches = self._reconcile(node, step.branches).map(function (branch) {
                            return {key: branch.key, label: branch.label, steps: lane(branch.steps)};
                        });
                    }

                    out.push(node);
                });

                // Keep the shape: nothing after a branching or terminal step.
                for (var i = 0; i < out.length - 1; i++) {
                    if (self._isBranching(out[i].kind) || self._isTerminal(out[i].kind)) {
                        out = out.slice(0, i + 1);
                        break;
                    }
                }
                return out;
            };

            return {version: 1, steps: lane(source.steps)};
        },

        /** id => {node, lane (array), index, parent, branchKey, number} */
        _index: function () {
            var map = {};
            var counter = 0;
            var walk = function (steps, parent, branchKey) {
                steps.forEach(function (node, i) {
                    counter++;
                    map[node.id] = {node: node, lane: steps, index: i, parent: parent, branchKey: branchKey, number: counter};
                    (node.branches || []).forEach(function (branch) {
                        walk(branch.steps, node, branch.key);
                    });
                });
            };
            walk(this.flow.steps, null, null);
            return map;
        },

        _countSteps: function (steps) {
            var self = this;
            return (steps || []).reduce(function (sum, node) {
                return sum + 1 + (node.branches || []).reduce(function (s, b) {
                    return s + self._countSteps(b.steps);
                }, 0);
            }, 0);
        },

        _countKind: function (kind) {
            var index = this._index();
            return Object.keys(index).filter(function (id) {
                return index[id].node.kind === kind;
            }).length;
        },

        _fields: function (node, data) {
            var fields = callOr(this._kind(node.kind).fields, [data, node, this.ctx, this], []);
            return Array.isArray(fields) ? fields : [];
        },

        /** Steps whose "node" fields point at id. */
        _refsTo: function (id) {
            var self = this;
            var index = this._index();
            var count = 0;
            Object.keys(index).forEach(function (other) {
                var node = index[other].node;
                if (other === id) {
                    return;
                }
                self._fields(node, node.data || {}).forEach(function (field) {
                    if (field.type === 'node' && node.data && node.data[field.key] === id) {
                        count++;
                    }
                });
            });
            return count;
        },

        _title: function (node) {
            var kind = this._kind(node.kind);
            // A title may name another step (e.g. "Go to Step 4: ..."); stop loops of those.
            if ((this.titleDepth || 0) > 2) {
                return kind.label;
            }
            this.titleDepth = (this.titleDepth || 0) + 1;
            try {
                return String(callOr(kind.title, [node.data || {}, node, this.ctx, this], kind.label) || kind.label);
            } finally {
                this.titleDepth--;
            }
        },

        _snapshot: function () {
            this.undoStack.push(this._json());
            if (this.undoStack.length > 100) {
                this.undoStack.shift();
            }
            this.redoStack = [];
        },

        _changed: function () {
            this.render();
            if (typeof this.o.onChange === 'function') {
                callOr(this.o.onChange, [this.getFlow(), this]);
            }
            this._scheduleValidate();
        },

        _scheduleValidate: function (delay) {
            var self = this;
            clearTimeout(this.timer);
            this.timer = setTimeout(function () {
                self.validate();
            }, delay === undefined ? this.o.validateDelay : delay);
        },

        _hasLocalChecks: function () {
            var kinds = this.kinds;
            return Object.keys(kinds).some(function (key) {
                return typeof kinds[key].validate === 'function';
            });
        },

        _localProblems: function () {
            var self = this;
            var index = this._index();
            var errors = [];
            var warnings = [];
            Object.keys(index).forEach(function (id) {
                var node = index[id].node;
                var kind = self._kind(node.kind);
                if (typeof kind.validate !== 'function') {
                    return;
                }
                var out = callOr(kind.validate, [node.data || {}, node, self.ctx, self], []);
                if (Array.isArray(out)) {
                    out = {errors: out};
                }
                (out.errors || []).forEach(function (m) { errors.push({nodeId: id, message: String(m)}); });
                (out.warnings || []).forEach(function (m) { warnings.push({nodeId: id, message: String(m)}); });
            });
            return {errors: errors, warnings: warnings};
        },

        _mergeProblems: function (a, b) {
            var out = {errors: [], warnings: []};
            var seen = {};
            [a, b].forEach(function (set) {
                if (!set) {
                    return;
                }
                ['errors', 'warnings'].forEach(function (type) {
                    (set[type] || []).forEach(function (p) {
                        if (!p || !p.message) {
                            return;
                        }
                        var key = type + '|' + (p.nodeId || '') + '|' + p.message;
                        if (!seen[key]) {
                            seen[key] = true;
                            out[type].push({nodeId: p.nodeId || null, message: String(p.message)});
                        }
                    });
                });
            });
            return out;
        },

        _problemsFor: function (id) {
            return {
                errors: this.problems.errors.filter(function (p) { return p.nodeId === id; }),
                warnings: this.problems.warnings.filter(function (p) { return p.nodeId === id; })
            };
        },

        // ==================== frame ====================

        _build: function () {
            var self = this;
            this.host.innerHTML = '';
            this.root = el('div', {class: 'afb' + (this.readOnly ? ' afb-readonly' : '') + (this.live ? ' afb-live' : '')});
            this.toolbar = el('div', {class: 'afb-toolbar'});
            this.problemBar = el('div', {class: 'afb-problems'});
            this.canvas = el('div', {class: 'afb-canvas'});
            if (this.o.height) {
                this.canvas.style.height = this.o.height;
            }
            this.stage = el('div', {class: 'afb-stage'});
            this.canvas.appendChild(this.stage);
            this.root.appendChild(this.toolbar);
            this.root.appendChild(this.problemBar);
            this.root.appendChild(this.canvas);
            this.host.appendChild(this.root);

            this._buildToolbar();
            this._bindPan();

            this._onKeyBound = function (e) { self._onKey(e); };
            this._onResizeBound = function () { self._closeMenu(); };
            document.addEventListener('keydown', this._onKeyBound);
            window.addEventListener('resize', this._onResizeBound);
            this.canvas.addEventListener('scroll', function () { self._closeMenu(); });
        },

        _buildToolbar: function () {
            var self = this;
            var t = this.t;
            var button = function (title, iconClass, fn, extra) {
                return el('button', {type: 'button', class: 'btn btn-sm btn-light afb-tool ' + (extra || ''), title: title, 'aria-label': title, onclick: fn}, [icon(iconClass)]);
            };

            this.toolbar.innerHTML = '';
            var left = el('div', {class: 'afb-toolbar-group'});

            if (!this.readOnly) {
                this.undoBtn = button(t.undo, this.icons.undo, function () { self.undo(); });
                this.redoBtn = button(t.redo, this.icons.redo, function () { self.redo(); });
                left.appendChild(this.undoBtn);
                left.appendChild(this.redoBtn);
                left.appendChild(el('span', {class: 'afb-sep'}));
            } else {
                left.appendChild(el('span', {class: 'badge bg-light text-dark afb-readonly-badge', text: t.readOnly}));
            }

            left.appendChild(button(t.zoomOut, this.icons.zoomOut, function () { self._setZoom(self.zoom - 0.1); }));
            this.zoomLabel = el('button', {type: 'button', class: 'btn btn-sm btn-light afb-zoom-label', title: '100%', onclick: function () { self._setZoom(1); self._center(); }, text: '100%'});
            left.appendChild(this.zoomLabel);
            left.appendChild(button(t.zoomIn, this.icons.zoomIn, function () { self._setZoom(self.zoom + 0.1); }));
            left.appendChild(button(t.fit, this.icons.fit, function () { self._fit(); }));

            var right = el('div', {class: 'afb-toolbar-group afb-toolbar-right'});
            this.statusEl = el('span', {class: 'afb-status'});
            right.appendChild(this.statusEl);

            var extra = this.o.toolbarExtra;
            if (extra) {
                (Array.isArray(extra) ? extra : [extra]).forEach(function (node) { right.appendChild(node); });
            }

            if (this.o.onSave && !this.readOnly) {
                this.saveBtn = el('button', {type: 'button', class: 'btn btn-sm btn-primary afb-save', onclick: function () { self.save(); }}, [icon(this.icons.save), ' ', el('span', {text: t.save})]);
                right.appendChild(this.saveBtn);
            } else {
                this.saveBtn = null;
            }

            this.toolbar.appendChild(left);
            this.toolbar.appendChild(right);
            this._renderStatus();
        },

        _renderStatus: function () {
            if (!this.statusEl) {
                return;
            }
            if (this.undoBtn) {
                this.undoBtn.disabled = !this.undoStack.length;
                this.redoBtn.disabled = !this.redoStack.length;
            }
            if (this.zoomLabel) {
                this.zoomLabel.textContent = Math.round(this.zoom * 100) + '%';
            }
            if (this.readOnly || !this.o.onSave) {
                this.statusEl.textContent = '';
                return;
            }
            var dirty = this.isDirty();
            this.statusEl.className = 'afb-status ' + (this.saving ? 'afb-status-saving' : dirty ? 'afb-status-dirty' : 'afb-status-saved');
            this.statusEl.textContent = this.saving ? this.t.saving : dirty ? this.t.unsaved : this.t.saved;
            if (this.saveBtn) {
                this.saveBtn.disabled = this.saving;
            }
        },

        _bindPan: function () {
            var self = this;
            var start = null;

            this.canvas.addEventListener('mousedown', function (e) {
                if (e.button !== 0 || e.target.closest('.afb-node, .afb-add, .afb-branch-head, button, input, select, textarea, a, label')) {
                    return;
                }
                start = {x: e.clientX, y: e.clientY, left: self.canvas.scrollLeft, top: self.canvas.scrollTop};
                self.canvas.classList.add('afb-panning');
                e.preventDefault();
            });
            window.addEventListener('mousemove', function (e) {
                if (!start) {
                    return;
                }
                self.canvas.scrollLeft = start.left - (e.clientX - start.x);
                self.canvas.scrollTop = start.top - (e.clientY - start.y);
            });
            window.addEventListener('mouseup', function () {
                if (start) {
                    start = null;
                    self.canvas.classList.remove('afb-panning');
                }
            });
            this.canvas.addEventListener('wheel', function (e) {
                if (!e.ctrlKey) {
                    return;
                }
                e.preventDefault();
                self._setZoom(self.zoom + (e.deltaY < 0 ? 0.1 : -0.1));
            }, {passive: false});
        },

        _onKey: function (e) {
            if (!document.body.contains(this.root) || document.querySelector('.afb-modal-back')) {
                return;
            }
            var mod = e.ctrlKey || e.metaKey;
            var key = (e.key || '').toLowerCase();

            if (key === 'escape') {
                if (this.menu) {
                    this._closeMenu();
                    return;
                }
                if (this.drawer) {
                    this._requestClose();
                }
                return;
            }
            if (mod && key === 's' && this.o.onSave && !this.readOnly) {
                e.preventDefault();
                this.save();
                return;
            }
            if (this.drawer || isEditable(e.target)) {
                return;
            }
            if (mod && key === 'z' && !e.shiftKey) {
                e.preventDefault();
                this.undo();
            } else if (mod && (key === 'y' || (key === 'z' && e.shiftKey))) {
                e.preventDefault();
                this.redo();
            }
        },

        _setZoom: function (zoom) {
            this.zoom = Math.max(0.3, Math.min(1.5, Math.round(zoom * 10) / 10));
            this.stage.style.zoom = this.zoom;
            this._renderStatus();
        },

        _fit: function () {
            this._setZoom(1);
            var tree = this.stage.firstChild;
            if (!tree) {
                return;
            }
            var width = tree.scrollWidth;
            var room = this.canvas.clientWidth - 32;
            if (width > room && width > 0) {
                this.zoom = Math.max(0.3, Math.floor((room / width) * 100) / 100);
                this.stage.style.zoom = this.zoom;
                this._renderStatus();
            }
            this._center();
        },

        _center: function () {
            var self = this;
            var go = function () {
                self.canvas.scrollLeft = Math.max(0, (self.canvas.scrollWidth - self.canvas.clientWidth) / 2);
            };
            go();
            if (global.requestAnimationFrame) {
                global.requestAnimationFrame(go);
            }
        },

        _cardEl: function (id) {
            var cards = this.stage.querySelectorAll('.afb-node');
            for (var i = 0; i < cards.length; i++) {
                if (cards[i].getAttribute('data-id') === id) {
                    return cards[i];
                }
            }
            return null;
        },

        // ==================== drawing ====================

        render: function () {
            var left = this.canvas.scrollLeft;
            var top = this.canvas.scrollTop;
            var still = calm();
            // where every piece is now (mid-glide pieces where they are seen), to glide from
            var before = !still && !this.firstPaint ? this._measure() : null;

            this.index = this._index();
            this.drawn = {};
            this.counters = [];
            this.stage.innerHTML = '';
            this._beat();
            this.stage.appendChild(el('div', {class: 'afb-tree'}, [this._lane(this.flow.steps, 'root', 0)]));
            this.stage.style.zoom = this.zoom;
            this.canvas.scrollLeft = left;
            this.canvas.scrollTop = top;
            this._forget();

            if (before) {
                this._glide(before);
            }
            this.firstPaint = false;
            this._count();
            this._renderStatus();
            this._renderProblems();
        },

        // ==================== motion ====================

        /**
         * The live connectors' beat, on the clock: every comet, landing and glow repeats every
         * 0.85s (CSS --afb-hop) or a whole number of those, so a delay of minus (now mod 6.8s)
         * puts what is drawn now in step with what was drawn before.
         */
        _beat: function () {
            if (this.stage) {
                this.stage.style.setProperty('--afb-t0', -(Date.now() % 6800) + 'ms');
            }
        },

        /**
         * Marks a piece of the drawing for the glide (data-afb-key) and gives it its entrance:
         * on the first draw after `delay` ms (rows further down later), later only when the
         * key is new. A redraw while it is still coming in carries on where it was (a negative
         * animation-delay), so stats, checks and saves never replay it.
         */
        _appear: function (node, key, delay) {
            node.setAttribute('data-afb-key', key);
            this.drawn[key] = true;
            var at = this._shownAt(key, delay);
            var since = Date.now() - at;
            if (since < ENTER_MS && !calm()) {
                node.classList.add('afb-enter');
                node.style.animationDelay = (-since) + 'ms';
                // once in, it drops the entrance, so the live glow (on the clock) can take over
                node.addEventListener('animationend', function done(e) {
                    if (e.target !== node || node.classList.contains('afb-flash')) {
                        return;
                    }
                    node.removeEventListener('animationend', done);
                    node.classList.remove('afb-enter');
                    node.style.animationDelay = '';
                });
            }
            return node;
        },

        _shownAt: function (key, delay) {
            if (this.shownAt[key] === undefined) {
                this.shownAt[key] = Date.now() + (this.firstPaint ? Math.max(0, Math.min(MAX_DELAY, delay || 0)) : 0);
            }
            return this.shownAt[key];
        },

        /** The first-draw delay of row `depth` (a row = a step, a link or a path label). */
        _rowDelay: function (depth) {
            return Math.min(MAX_DELAY, Math.max(0, depth) * ROW_MS);
        },

        /** Pieces gone from the flow lose their timing (an undo brings them back with an entrance). */
        _forget: function () {
            var self = this;
            Object.keys(this.shownAt).forEach(function (key) {
                if (!self.drawn[key]) {
                    delete self.shownAt[key];
                }
            });
            Object.keys(this.countState).forEach(function (key) {
                if (!self.index[key.split('|')[0]]) {
                    delete self.countState[key];
                }
            });
        },

        _measure: function () {
            var out = {};
            var pieces = this.stage.querySelectorAll('[data-afb-key]');
            for (var i = 0; i < pieces.length; i++) {
                out[pieces[i].getAttribute('data-afb-key')] = {el: pieces[i], rect: pieces[i].getBoundingClientRect()};
            }
            return out;
        },

        /** FLIP: what moved starts where it was and glides to its new place; a removed step fades out. */
        _glide: function (before) {
            var self = this;
            var zoom = this.zoom || 1;
            var moved = [];
            var pieces = this.stage.querySelectorAll('[data-afb-key]');

            for (var i = 0; i < pieces.length; i++) {
                var was = before[pieces[i].getAttribute('data-afb-key')];
                if (!was) {
                    continue;
                }
                var now = pieces[i].getBoundingClientRect();
                var dx = (was.rect.left - now.left) / zoom;
                var dy = (was.rect.top - now.top) / zoom;
                if (Math.abs(dx) > 0.5 || Math.abs(dy) > 0.5) {
                    pieces[i].style.transition = 'none';
                    pieces[i].style.transform = 'translate(' + dx + 'px, ' + dy + 'px)';
                    moved.push(pieces[i]);
                }
            }

            var stageBox = null;
            Object.keys(before).forEach(function (key) {
                if (key.indexOf('n:') !== 0 || self.drawn[key]) {
                    return;
                }
                // a step that is gone: its old card fades where it was
                var ghost = before[key].el;
                var r = before[key].rect;
                stageBox = stageBox || self.stage.getBoundingClientRect();
                ghost.removeAttribute('data-afb-key');
                ghost.removeAttribute('tabindex');
                ghost.setAttribute('aria-hidden', 'true');
                ghost.classList.remove('afb-enter', 'afb-node-active', 'afb-flash');
                ghost.style.animationDelay = '';
                ghost.style.transition = 'none';
                ghost.style.transform = 'none';
                ghost.style.left = ((r.left - stageBox.left) / zoom) + 'px';
                ghost.style.top = ((r.top - stageBox.top) / zoom) + 'px';
                ghost.style.width = (r.width / zoom) + 'px';
                ghost.classList.add('afb-ghost');
                self.stage.appendChild(ghost);
                setTimeout(function () { remove(ghost); }, GHOST_MS + 40);
            });

            if (!moved.length) {
                return;
            }
            void this.stage.offsetWidth;
            moved.forEach(function (piece) {
                piece.style.transition = 'transform ' + MOVE_MS + 'ms cubic-bezier(0.2, 0.7, 0.3, 1)';
                piece.style.transform = '';
                var done = function (e) {
                    if (e && e.target !== piece) {
                        return;
                    }
                    piece.style.transition = '';
                    piece.removeEventListener('transitionend', done);
                };
                piece.addEventListener('transitionend', done);
                setTimeout(done, MOVE_MS + 60);
            });
        },

        /**
         * A number that counts up: from 0 when it first shows (once its step is in), from the
         * number shown before when it changes. key starts with the step id ("s2|reached").
         */
        _num: function (key, value, grouped, startAt) {
            var span = el('span', {class: 'afb-num'});
            var now = Date.now();
            var st = this.countState[key];
            var changed = false;

            if (calm()) {
                st = {from: value, to: value, t0: 0};
            } else if (!st) {
                st = {from: 0, to: value, t0: Math.max(now, startAt || now)};
            } else if (st.to !== value) {
                st = {from: this._countAt(st, now), to: value, t0: now};
                changed = true;
            }
            this.countState[key] = st;

            span.textContent = numText(this._countAt(st, now), grouped);
            if (st.from !== st.to && now - st.t0 < COUNT_MS) {
                this.counters.push({el: span, st: st, grouped: grouped});
                if (changed) {
                    span.classList.add('afb-num-bump');
                }
            }
            return span;
        },

        _countAt: function (st, now) {
            var t = Math.max(0, Math.min(1, (now - st.t0) / COUNT_MS));
            return st.from + (st.to - st.from) * (1 - Math.pow(1 - t, 3));
        },

        _count: function () {
            var self = this;
            if (this.rafId || !this.counters.length) {
                return;
            }
            if (!global.requestAnimationFrame) {
                this.counters.forEach(function (c) { c.el.textContent = numText(c.st.to, c.grouped); });
                this.counters = [];
                return;
            }
            var frame = function () {
                var now = Date.now();
                self.counters = self.counters.filter(function (c) {
                    if (!c.el.isConnected) {
                        return false;
                    }
                    c.el.textContent = numText(self._countAt(c.st, now), c.grouped);
                    return now - c.st.t0 < COUNT_MS;
                });
                self.rafId = self.counters.length ? global.requestAnimationFrame(frame) : 0;
            };
            this.rafId = global.requestAnimationFrame(frame);
        },

        // ==================== the drawing ====================

        /** laneKey names the lane ("root", or "<step id>/<path key>"); depth is its first row. */
        _lane: function (steps, laneKey, depth) {
            var self = this;
            var lane = el('div', {class: 'afb-lane'});
            var lockedFirst = steps.length && this._kind(steps[0].kind).fixed;
            var row = depth;

            if (!lockedFirst) {
                lane.appendChild(this._slot(steps, 0, 'l:in:' + (steps.length ? steps[0].id : laneKey + '>'), row));
            }

            steps.forEach(function (node, i) {
                lane.appendChild(self._card(node, row));

                if (self._isBranching(node.kind)) {
                    lane.appendChild(self._split(node, row + 1));
                    return;
                }
                if (self._isTerminal(node.kind)) {
                    return;
                }

                row++;
                var next = steps[i + 1];
                lane.appendChild(self._slot(steps, i + 1, 'l:' + (next ? 'in:' + next.id : 'tail:' + laneKey), row));
                if (i === steps.length - 1) {
                    lane.appendChild(self._endMark(laneKey, row));
                }
            });

            if (!steps.length) {
                lane.appendChild(this._endMark(laneKey, row));
            }

            return lane;
        },

        _slot: function (steps, index, key, row) {
            var self = this;
            // the line is shaded from the step above to the step below; its row sets when its comets run
            var style = {'--afb-row': String(row)};
            if (index > 0 && steps[index - 1]) {
                style['--afb-from'] = this._kind(steps[index - 1].kind).color || '#556ee6';
            }
            if (steps[index]) {
                style['--afb-to'] = this._kind(steps[index].kind).color || '#556ee6';
            }
            var wrap = el('div', {class: 'afb-link', style: style}, [el('div', {class: 'afb-line'})]);

            if (!this.readOnly) {
                var add = el('button', {type: 'button', class: 'afb-add', title: this.t.addTitle, 'aria-label': this.t.addTitle}, [el('span', {text: '+'})]);
                add.addEventListener('click', function (e) {
                    e.stopPropagation();
                    self._openMenu(add, steps, index);
                });
                wrap.appendChild(add);
                wrap.appendChild(el('div', {class: 'afb-line afb-line-in'}));
            }

            return this._appear(wrap, key, this._rowDelay(row) - ROW_MS / 2);
        },

        _endMark: function (laneKey, row) {
            return this._appear(el('div', {class: 'afb-end', title: this.t.endOfPathTitle}, [el('span', {text: this.t.endOfPath})]), 'e:' + laneKey, this._rowDelay(row) + ROW_MS / 2);
        },

        _card: function (node, row) {
            var self = this;
            var kind = this._kind(node.kind);
            var info = this.index[node.id];
            var problems = this._problemsFor(node.id);
            var stat = ((this.stats && this.stats.nodes) || {})[node.id] || null;
            var data = node.data || {};
            var summary = String(callOr(kind.summary, [data, node, this.ctx, this], '') || '');
            var key = 'n:' + node.id;
            var appearsAt = this._shownAt(key, this._rowDelay(row));

            var classes = 'afb-node';
            if (stat && stat.text && this._busy(String(stat.text))) {
                classes += ' afb-node-busy';
            }
            if (problems.errors.length) {
                classes += ' afb-has-error';
            } else if (problems.warnings.length) {
                classes += ' afb-has-warning';
            }
            if (this.openId === node.id) {
                classes += ' afb-node-active';
            }

            var card = el('div', {class: classes, tabindex: '0', role: 'button', 'data-id': node.id, style: {'--afb-kind': kind.color || '#556ee6'}}, [
                el('div', {class: 'afb-node-head'}, [
                    el('span', {class: 'afb-node-icon'}, [icon(kind.icon || 'bx bx-square')]),
                    el('span', {class: 'afb-node-kind', text: kind.label}),
                    el('span', {class: 'afb-node-num', text: '#' + (info ? info.number : '')})
                ]),
                el('div', {class: 'afb-node-title text-dark', text: clip(this._title(node), 90)}),
                summary ? el('div', {class: 'afb-node-summary text-secondary', text: summary}) : null,
                stat && stat.text ? this._stats(node, String(stat.text), appearsAt + ENTER_MS / 2) : null,
                problems.errors.length
                    ? el('div', {class: 'afb-node-problem afb-problem-error'}, [icon(this.icons.error), ' ', el('span', {text: problems.errors[0].message})])
                    : problems.warnings.length
                        ? el('div', {class: 'afb-node-problem afb-problem-warning'}, [icon(this.icons.warning), ' ', el('span', {text: problems.warnings[0].message})])
                        : null
            ]);

            card.addEventListener('click', function () { self.openNode(node.id); });
            card.addEventListener('keydown', function (e) {
                // a number inside that opens something answers its own keys
                if (e.target !== card) {
                    return;
                }
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    self.openNode(node.id);
                }
            });

            return this._appear(card, key, this._rowDelay(row));
        },

        /** True when a "here now" chip of the step's stats counts someone (not "0 here"). */
        _busy: function (text) {
            var live = this.statsLive;
            return text.split(/\s*·\s*/).some(function (part) {
                var n = part.match(/\d[\d,]*/);
                return live.test(part) && !!n && parseInt(n[0].replace(/,/g, ''), 10) > 0;
            });
        },

        /**
         * May this number open what it counts (options.statOpen)? Its title, or ''. Only a
         * number above 0, and only on a page that handles the click (options.onStat).
         */
        _opens: function (info) {
            if (typeof this.o.onStat !== 'function' || typeof this.o.statOpen !== 'function' || !(info.count > 0)) {
                return '';
            }
            try {
                return String(this.o.statOpen(info, this) || '');
            } catch (e) {
                return '';
            }
        },

        /** A number that opens something: a button that never also opens the step's editor. */
        _openable: function (box, title, info) {
            var self = this;
            box.setAttribute('type', 'button');
            box.setAttribute('title', title);
            box.setAttribute('aria-label', title);
            box.addEventListener('click', function (e) {
                e.stopPropagation();
                self.o.onStat(info, self);
            });
            box.addEventListener('keydown', function (e) {
                e.stopPropagation();
            });
            return box;
        },

        /** "12 passed · 3 here" as chips; each chip's first whole number counts up. */
        _stats: function (node, text, startAt) {
            var self = this;
            var id = node.id;
            var box = el('div', {class: 'afb-node-stats'});
            text.split(/\s*·\s*/).forEach(function (part) {
                part = part.trim();
                if (!part) {
                    return;
                }
                var m = /\d\.\d/.test(part) ? null : part.match(/^(.*?)(\d{1,3}(?:,\d{3})+|\d+)(.*)$/);
                var info = m ? {nodeId: id, kind: node.kind, words: (m[1] + ' ' + m[3]).replace(/\s+/g, ' ').trim(), count: parseInt(m[2].replace(/,/g, ''), 10)} : null;
                var opens = info ? self._opens(info) : '';
                var chip = el(opens ? 'button' : 'span', {class: 'afb-stat' + (self.statsLive.test(part) ? ' afb-stat-live' : '') + (opens ? ' afb-stat-open' : ''), title: part});
                if (opens) {
                    self._openable(chip, opens, info);
                }
                if (m) {
                    if (m[1].trim()) {
                        chip.appendChild(document.createTextNode(m[1].trim()));
                    }
                    chip.appendChild(self._num(id + '|' + (m[1] + '#' + m[3]).trim(), parseInt(m[2].replace(/,/g, ''), 10), m[2].indexOf(',') >= 0, startAt));
                    if (m[3].trim()) {
                        chip.appendChild(document.createTextNode(m[3].trim()));
                    }
                } else {
                    chip.textContent = part;
                }
                box.appendChild(chip);
            });
            return box;
        },

        _split: function (node, row) {
            var self = this;
            var kind = this._kind(node.kind);
            var stat = ((this.stats && this.stats.nodes) || {})[node.id] || {};
            var counts = stat.branches || {};
            var branchRows = el('div', {class: 'afb-branches'});
            var middle = ((node.branches || []).length - 1) / 2;

            (node.branches || []).forEach(function (branch, j) {
                var laneKey = node.id + '/' + branch.key;
                var headKey = 'h:' + laneKey;
                var count = parseInt(counts[branch.key], 10);
                var info = {nodeId: node.id, kind: node.kind, branch: branch.key, label: branch.label, count: isNaN(count) ? 0 : count};
                var opens = self._opens(info);
                var head = el(opens ? 'button' : 'div', {class: 'afb-branch-head' + (opens ? ' afb-branch-open' : ''), title: branch.label}, [el('span', {class: 'afb-branch-label', text: branch.label})]);
                if (opens) {
                    self._openable(head, opens, info);
                }
                if (counts[branch.key] !== undefined && counts[branch.key] !== null) {
                    var n = count;
                    head.appendChild(el('span', {class: 'afb-branch-count'}, [
                        isNaN(n) ? String(counts[branch.key]) : self._num(node.id + '|b:' + branch.key, n, false, self._shownAt(headKey, self._rowDelay(row)) + ENTER_MS / 2)
                    ]));
                }
                // which way the light runs along the bar: out from the middle towards this path
                var side = j < middle ? ' afb-branch-l' : (j > middle ? ' afb-branch-r' : '');
                var lane = el('div', {class: 'afb-branch' + side}, [
                    self._appear(el('div', {class: 'afb-line afb-line-short'}), 'b:' + laneKey, self._rowDelay(row) - ROW_MS / 2),
                    self._appear(head, headKey, self._rowDelay(row)),
                    self._lane(branch.steps, laneKey, row + 1)
                ]);
                // the path's stretch of the bar fades in with its label
                var barAt = self._shownAt('bar:' + laneKey, self._rowDelay(row) - ROW_MS / 2);
                self.drawn['bar:' + laneKey] = true;
                if (Date.now() - barAt < ENTER_MS && !calm()) {
                    lane.classList.add('afb-enter-bar');
                    lane.style.setProperty('--afb-bar-delay', (barAt - Date.now()) + 'ms');
                }
                branchRows.appendChild(lane);
            });

            return el('div', {class: 'afb-split', style: {'--afb-kind': kind.color || '#556ee6', '--afb-row': String(row)}}, [
                this._appear(el('div', {class: 'afb-line afb-line-short'}), 's:' + node.id, this._rowDelay(row) - ROW_MS),
                branchRows
            ]);
        },

        _renderProblems: function () {
            var self = this;
            var bar = this.problemBar;
            var errors = this.problems.errors;
            var warnings = this.problems.warnings;
            bar.innerHTML = '';

            if (!errors.length && !warnings.length) {
                bar.className = 'afb-problems afb-problems-ok';
                bar.appendChild(el('span', {class: 'text-success'}, [icon(this.icons.ok), ' ', this.t.allGood]));
                return;
            }

            bar.className = 'afb-problems' + (errors.length ? ' afb-problems-error' : ' afb-problems-warning');

            var head = el('div', {class: 'afb-problems-head'});
            if (errors.length) {
                head.appendChild(el('span', {class: 'afb-pill afb-pill-error'}, [icon(this.icons.error), ' ', fmt(this.t.errors, {n: errors.length})]));
            }
            if (warnings.length) {
                head.appendChild(el('span', {class: 'afb-pill afb-pill-warning'}, [icon(this.icons.warning), ' ', fmt(this.t.warnings, {n: warnings.length})]));
            }
            head.appendChild(el('button', {type: 'button', class: 'btn btn-link btn-sm afb-problems-toggle', text: this.problemsOpen ? this.t.hideList : this.t.showList, onclick: function () {
                self.problemsOpen = !self.problemsOpen;
                self._renderProblems();
            }}));
            bar.appendChild(head);

            if (!this.problemsOpen) {
                return;
            }

            var list = el('ul', {class: 'afb-problems-list'});
            var add = function (p, type) {
                var item = el('li', {class: 'afb-problem-' + type}, [
                    icon(type === 'error' ? self.icons.error : self.icons.warning), ' ',
                    p.nodeId && self.index[p.nodeId]
                        ? el('a', {href: '#', class: 'afb-problem-link', text: self.nodeLabel(p.nodeId), onclick: function (e) {
                            e.preventDefault();
                            self.focusNode(p.nodeId);
                            self.openNode(p.nodeId);
                        }})
                        : null,
                    p.nodeId && self.index[p.nodeId] ? ': ' : '',
                    el('span', {class: 'text-dark', text: p.message})
                ]);
                list.appendChild(item);
            };
            errors.forEach(function (p) { add(p, 'error'); });
            warnings.forEach(function (p) { add(p, 'warning'); });
            bar.appendChild(list);
        },

        // ==================== add menu ====================

        _openMenu: function (anchor, steps, index) {
            var self = this;
            this._closeMenu();

            var following = index < steps.length;
            var groups = [];
            var byGroup = {};
            // 1.3.0: a step that ends a path (End, Go to, Hand over...) never comes before other
            // steps. Where the rest of the path is one such step, picking another takes its place;
            // elsewhere they show greyed out, so they can still be found.
            var swap = following && steps.length - index === 1 && this._isTerminal(steps[index].kind) ? steps[index] : null;
            var endLabel = '';
            Object.keys(this.kinds).forEach(function (key) {
                if (!endLabel && self.kinds[key].terminal && self.kinds[key].addable !== false && key === 'end') {
                    endLabel = self.kinds[key].label;
                }
            });

            Object.keys(this.kinds).forEach(function (key) {
                var kind = self.kinds[key];
                if (kind.addable === false || (kind.single && self._countKind(key) > 0)) {
                    return;
                }
                if (kind.terminal && swap && swap.kind === key) {
                    return; // already there
                }
                var item = {key: key, hint: kind.hint, mode: 'add'};
                if (kind.terminal && following) {
                    if (swap) {
                        item.mode = 'swap';
                        item.hint = fmt(self.t.swapsEnd, {label: self._kind(swap.kind).label});
                    } else {
                        item.mode = 'off';
                        item.hint = endLabel ? fmt(self.t.onlyAtEnd, {label: endLabel}) : self.t.onlyAtEndPlain;
                    }
                }
                var group = kind.group || '';
                if (!byGroup[group]) {
                    byGroup[group] = [];
                    groups.push(group);
                }
                byGroup[group].push(item);
            });

            var menu = el('div', {class: 'afb-menu', role: 'menu'}, [el('div', {class: 'afb-menu-title text-dark', text: this.t.addStep})]);

            if (!groups.length) {
                menu.appendChild(el('div', {class: 'afb-menu-empty text-secondary', text: this.t.nothingToAdd}));
            }

            groups.forEach(function (group) {
                if (group) {
                    menu.appendChild(el('div', {class: 'afb-menu-group', text: group}));
                }
                byGroup[group].forEach(function (entry) {
                    var key = entry.key;
                    var kind = self.kinds[key];
                    var off = entry.mode === 'off';
                    var attrs = {type: 'button', class: 'afb-menu-item' + (off ? ' afb-menu-item-off' : ''), role: 'menuitem', style: {'--afb-kind': kind.color || '#556ee6'}};
                    if (off) {
                        attrs['aria-disabled'] = 'true';
                        attrs.tabindex = '-1';
                    }
                    var item = el('button', attrs, [
                        el('span', {class: 'afb-node-icon'}, [icon(kind.icon || 'bx bx-square')]),
                        el('span', {class: 'afb-menu-text'}, [
                            el('span', {class: 'afb-menu-label text-dark', text: kind.label}),
                            entry.hint ? el('span', {class: 'afb-menu-hint text-secondary', text: entry.hint}) : null
                        ])
                    ]);
                    item.addEventListener('click', function () {
                        if (off) {
                            return;
                        }
                        self._closeMenu();
                        if (entry.mode === 'swap') {
                            self._swapEnd(key, steps, index);
                        } else {
                            self._insert(key, steps, index);
                        }
                    });
                    menu.appendChild(item);
                });
            });

            document.body.appendChild(menu);
            this.menu = menu;

            var rect = anchor.getBoundingClientRect();
            var width = menu.offsetWidth;
            var height = menu.offsetHeight;
            var left = Math.min(Math.max(8, rect.left + rect.width / 2 - width / 2), window.innerWidth - width - 8);
            var top = rect.bottom + 6;
            if (top + height > window.innerHeight - 8) {
                top = Math.max(8, rect.top - height - 6);
                menu.classList.add('afb-menu-up');
            }
            menu.style.left = left + 'px';
            menu.style.top = top + 'px';

            this._menuAway = function (e) {
                if (self.menu && !self.menu.contains(e.target)) {
                    self._closeMenu();
                }
            };
            setTimeout(function () {
                document.addEventListener('mousedown', self._menuAway);
            }, 0);

            var first = menu.querySelector('.afb-menu-item:not(.afb-menu-item-off)');
            if (first) {
                first.focus();
            }
        },

        _closeMenu: function () {
            if (this.menu) {
                if (this.menu.parentNode) {
                    this.menu.parentNode.removeChild(this.menu);
                }
                this.menu = null;
                document.removeEventListener('mousedown', this._menuAway);
            }
        },

        /** Puts a path-ending step in place of the one ending the path at steps[index] (1.3.0). */
        _swapEnd: function (kindKey, steps, index) {
            var old = steps[index];
            this._snapshot();
            var node = this._newNode(kindKey);
            // "Go to" steps pointing at the old one keep working
            if (old && this._refsTo(old.id)) {
                node.id = old.id;
            }
            steps.splice(index, 1, node);
            this._changed();
            this.openNode(node.id);
        },

        _insert: function (kindKey, steps, index) {
            this._snapshot();
            var node = this._newNode(kindKey);

            if (this._isBranching(kindKey)) {
                var rest = steps.splice(index);
                if (rest.length) {
                    var wanted = this._kind(kindKey).continueBranch;
                    var target = null;
                    node.branches.forEach(function (branch) {
                        if (!target && branch.key === wanted) {
                            target = branch;
                        }
                    });
                    target = target || node.branches[0];
                    if (target) {
                        target.steps = rest;
                    } else {
                        Array.prototype.push.apply(steps, rest);
                        steps.splice(index, 0, node);
                        this._changed();
                        this.openNode(node.id);
                        return;
                    }
                }
                steps.push(node);
            } else {
                steps.splice(index, 0, node);
            }

            this._changed();
            this.openNode(node.id);
        },

        // ==================== step editor ====================

        _openDrawer: function (node) {
            var self = this;
            var kind = this._kind(node.kind);
            var t = this.t;

            this.openId = node.id;
            var card = this._cardEl(node.id);
            if (card) {
                card.classList.add('afb-node-active');
            }

            var draft = copyOf(node.data || {});
            var d = {
                node: node,
                kind: kind,
                draft: draft,
                start: JSON.stringify(draft),
                actionState: {}
            };

            var info = this._index()[node.id];
            var backdrop = el('div', {class: 'afb-backdrop'});
            backdrop.addEventListener('mousedown', function () { self._requestClose(); });

            var drawer = el('div', {class: 'afb-drawer', role: 'dialog', 'aria-modal': 'true', style: {'--afb-kind': kind.color || '#556ee6'}});
            // straight from one step's editor to another's: no slide out and in again
            var closing = document.querySelectorAll('.afb-drawer.afb-closing, .afb-backdrop.afb-closing');
            if (closing.length) {
                Array.prototype.forEach.call(closing, remove);
                drawer.style.animation = 'none';
                backdrop.style.animation = 'none';
            }
            var head = el('div', {class: 'afb-drawer-head'}, [
                el('span', {class: 'afb-node-icon'}, [icon(kind.icon || 'bx bx-square')]),
                el('div', {class: 'afb-drawer-titles'}, [
                    el('div', {class: 'afb-drawer-title text-dark', text: kind.label}),
                    el('div', {class: 'afb-drawer-sub text-secondary', text: t.step + ' ' + (info ? info.number : '')})
                ]),
                el('button', {type: 'button', class: 'btn btn-light btn-sm afb-drawer-close', title: t.close, 'aria-label': t.close, onclick: function () { self._requestClose(); }}, [icon(this.icons.close)])
            ]);

            d.problemsBox = el('div', {class: 'afb-drawer-problems'});
            d.form = el('div', {class: 'row g-3 afb-form'});
            d.actionsBox = el('div', {class: 'afb-actions'});
            d.body = el('div', {class: 'afb-drawer-body'}, [
                d.problemsBox,
                kind.editorNote ? el('div', {class: 'afb-note afb-note-info', text: kind.editorNote}) : null,
                d.form,
                d.actionsBox
            ]);
            d.foot = el('div', {class: 'afb-drawer-foot'});

            drawer.appendChild(head);
            drawer.appendChild(d.body);
            drawer.appendChild(d.foot);
            document.body.appendChild(backdrop);
            document.body.appendChild(drawer);
            document.body.classList.add('afb-drawer-open');

            d.el = drawer;
            d.backdrop = backdrop;
            this.drawer = d;

            this._renderForm();
            this._renderActions();
            this._renderFoot();
            this._refreshDrawerProblems();

            setTimeout(function () {
                var first = d.form.querySelector('input:not([type=checkbox]):not([type=radio]), textarea, select');
                if (first && !self.readOnly) {
                    first.focus();
                }
            }, 30);
        },

        _closeDrawer: function () {
            var d = this.drawer;
            if (!d) {
                return;
            }
            var gone = [d.el, d.backdrop];
            if (calm()) {
                gone.forEach(remove);
            } else {
                gone.forEach(function (node) { node.classList.add('afb-closing'); });
                setTimeout(function () { gone.forEach(remove); }, DRAWER_OUT_MS);
            }
            document.body.classList.remove('afb-drawer-open');
            var card = this._cardEl(this.openId);
            if (card) {
                card.classList.remove('afb-node-active');
            }
            this.drawer = null;
            this.openId = null;
        },

        _requestClose: function () {
            var self = this;
            var d = this.drawer;
            if (!d) {
                return;
            }
            if (this.readOnly || JSON.stringify(d.draft) === d.start) {
                this._closeDrawer();
                return;
            }
            modal({title: this.t.dropChangesTitle, text: this.t.dropChangesText, okText: this.t.dropChanges, cancelText: this.t.keepEditing, danger: true}, this.t).then(function (ok) {
                if (ok) {
                    self._closeDrawer();
                }
            });
        },

        _refreshDrawerProblems: function () {
            var d = this.drawer;
            if (!d) {
                return;
            }
            var self = this;
            var problems = this._problemsFor(d.node.id);
            d.problemsBox.innerHTML = '';
            problems.errors.forEach(function (p) {
                d.problemsBox.appendChild(el('div', {class: 'afb-note afb-note-error'}, [icon(self.icons.error), ' ', el('span', {text: p.message})]));
            });
            problems.warnings.forEach(function (p) {
                d.problemsBox.appendChild(el('div', {class: 'afb-note afb-note-warning'}, [icon(self.icons.warning), ' ', el('span', {text: p.message})]));
            });
        },

        _renderFoot: function () {
            var self = this;
            var d = this.drawer;
            var t = this.t;
            var node = d.node;
            var kind = d.kind;
            d.foot.innerHTML = '';

            if (this.readOnly) {
                d.foot.appendChild(el('div', {class: 'afb-foot-right'}, [
                    el('button', {type: 'button', class: 'btn btn-primary', text: t.close, onclick: function () { self._closeDrawer(); }})
                ]));
                return;
            }

            var info = this._index()[node.id];
            var left = el('div', {class: 'afb-foot-left'});

            if (!kind.fixed) {
                left.appendChild(el('button', {type: 'button', class: 'btn btn-outline-danger btn-sm', title: t.remove, onclick: function () { self._remove(node.id); }}, [icon(this.icons.remove), ' ', t.remove]));
            }

            if (info && !kind.fixed && !this._isBranching(node.kind) && !this._isTerminal(node.kind) && !(kind.single)) {
                left.appendChild(el('button', {type: 'button', class: 'btn btn-light btn-sm', title: t.copy, onclick: function () { self._duplicate(node.id); }}, [icon(this.icons.copy), ' ', t.copy]));
            }

            if (info && this._canMove(info, -1)) {
                left.appendChild(el('button', {type: 'button', class: 'btn btn-light btn-sm', title: t.moveUp, 'aria-label': t.moveUp, onclick: function () { self._move(node.id, -1); }}, [icon(this.icons.up)]));
            }
            if (info && this._canMove(info, 1)) {
                left.appendChild(el('button', {type: 'button', class: 'btn btn-light btn-sm', title: t.moveDown, 'aria-label': t.moveDown, onclick: function () { self._move(node.id, 1); }}, [icon(this.icons.down)]));
            }

            d.foot.appendChild(left);
            d.foot.appendChild(el('div', {class: 'afb-foot-right'}, [
                el('button', {type: 'button', class: 'btn btn-light', text: t.cancel, onclick: function () { self._requestClose(); }}),
                el('button', {type: 'button', class: 'btn btn-primary afb-done', text: t.done, onclick: function () { self._applyDraft(); }})
            ]));
        },

        _canMove: function (info, dir) {
            var node = info.node;
            var kind = this._kind(node.kind);
            if (kind.fixed || this._isBranching(node.kind) || this._isTerminal(node.kind)) {
                return false;
            }
            var other = info.lane[info.index + dir];
            if (!other) {
                return false;
            }
            if (dir < 0) {
                return !this._kind(other.kind).fixed;
            }
            return !this._isBranching(other.kind) && !this._isTerminal(other.kind);
        },

        _applyDraft: function () {
            var self = this;
            var d = this.drawer;
            if (!d || this.readOnly) {
                this._closeDrawer();
                return;
            }

            var info = this._index()[d.node.id];
            if (!info) {
                this._closeDrawer();
                return;
            }

            var target = info.node;
            var data = copyOf(d.draft);

            if (JSON.stringify(data) === JSON.stringify(target.data || {})) {
                this._closeDrawer();
                return;
            }

            if (this._isBranching(target.kind)) {
                var probe = {id: target.id, kind: target.kind, data: data};
                var keys = this._branchDefs(probe).map(function (def) { return def.key; });
                var dropped = (target.branches || []).filter(function (branch) {
                    return keys.indexOf(branch.key) < 0 && self._countSteps(branch.steps) > 0;
                });
                var apply = function () {
                    self._snapshot();
                    target.data = data;
                    target.branches = self._reconcile(probe, target.branches);
                    self._closeDrawer();
                    self._changed();
                };

                if (dropped.length) {
                    modal({
                        title: this.t.branchesDropTitle,
                        text: fmt(this.t.branchesDropText, {list: dropped.map(function (b) {
                            return '"' + b.label + '" (' + fmt(self.t.stepsCount, {n: self._countSteps(b.steps)}) + ')';
                        }).join(', ')}),
                        okText: this.t.remove,
                        danger: true
                    }, this.t).then(function (ok) {
                        if (ok) {
                            apply();
                        }
                    });
                    return;
                }

                apply();
                return;
            }

            this._snapshot();
            target.data = data;
            this._closeDrawer();
            this._changed();
        },

        _remove: function (id) {
            var self = this;
            var info = this._index()[id];
            if (!info) {
                return;
            }
            var node = info.node;
            var label = this.nodeLabel(id);
            var refs = this._refsTo(id);
            var note = refs ? fmt(this.t.refsWarn, {n: refs}) : null;
            var filled = (node.branches || []).filter(function (b) { return b.steps.length > 0; });

            var finish = function (keepKey) {
                var live = self._index()[id];
                if (!live) {
                    return;
                }
                self._snapshot();
                var kept = [];
                (live.node.branches || []).forEach(function (b) {
                    if (keepKey !== null && b.key === keepKey) {
                        kept = b.steps;
                    }
                });
                Array.prototype.splice.apply(live.lane, [live.index, 1].concat(kept));
                self._closeDrawer();
                self._changed();
            };

            if (filled.length) {
                var choices = filled.map(function (b) {
                    return {value: 'keep:' + b.key, label: fmt(self.t.keepPath, {label: b.label})};
                });
                choices.push({value: 'drop', label: this.t.dropAll});
                modal({title: this.t.removeTitle, text: fmt(this.t.removeBranchingText, {label: label}), note: note, choices: choices, okText: this.t.remove, danger: true}, this.t).then(function (picked) {
                    if (!picked) {
                        return;
                    }
                    finish(picked === 'drop' ? null : String(picked).slice(5));
                });
                return;
            }

            modal({title: this.t.removeTitle, text: fmt(this.t.removeText, {label: label}), note: note, okText: this.t.remove, danger: true}, this.t).then(function (ok) {
                if (ok) {
                    finish(null);
                }
            });
        },

        _duplicate: function (id) {
            var info = this._index()[id];
            if (!info) {
                return;
            }
            var d = this.drawer;
            this._snapshot();
            var data = d && d.node.id === id ? copyOf(d.draft) : copyOf(info.node.data);
            var copy = {id: this._newId(info.node.kind), kind: info.node.kind, data: data};
            info.lane.splice(info.index + 1, 0, copy);
            this._closeDrawer();
            this._changed();
            this.focusNode(copy.id);
        },

        _move: function (id, dir) {
            var info = this._index()[id];
            if (!info || !this._canMove(info, dir)) {
                return;
            }
            var d = this.drawer;
            this._snapshot();
            if (d && d.node.id === id) {
                info.node.data = copyOf(d.draft);
            }
            var lane = info.lane;
            var other = lane[info.index + dir];
            lane[info.index + dir] = info.node;
            lane[info.index] = other;
            this._closeDrawer();
            this._changed();
            this.focusNode(id);
        },

        // ==================== fields ====================

        _renderForm: function () {
            var self = this;
            var d = this.drawer;
            var scroll = d.body.scrollTop;
            d.form.innerHTML = '';

            this._fields(d.node, d.draft).forEach(function (field) {
                if (field.showIf && !callOr(field.showIf, [d.draft, self.ctx, d.node], true)) {
                    return;
                }
                var col = Math.max(1, Math.min(12, parseInt(field.col || 12, 10)));
                var wrap = el('div', {class: 'col-12' + (col < 12 ? ' col-sm-' + col : '')});
                self._field(field, d.draft, wrap, function () { self._renderForm(); self._renderActions(); });
                d.form.appendChild(wrap);
            });

            d.body.scrollTop = scroll;
        },

        _label: function (field, forId) {
            if (!field.label) {
                return null;
            }
            return el('label', {class: 'form-label text-dark fw-semibold', for: forId}, [
                field.label,
                field.required ? el('span', {class: 'text-danger', text: ' *'}) : null
            ]);
        },

        _help: function (field) {
            return field.help ? el('div', {class: 'form-text text-body-secondary', text: field.help}) : null;
        },

        _options: function (field, data) {
            var options = callOr(field.options, [data, this.ctx, this], []);
            return (Array.isArray(options) ? options : []).map(function (o) {
                return typeof o === 'object' && o !== null ? o : {value: o, label: String(o)};
            });
        },

        /** Builds one field into wrap. rerender() redraws the form (for fields others depend on). */
        _field: function (field, data, wrap, rerender) {
            var self = this;
            var id = randomKey('afbf');
            var value = data[field.key];
            var disabled = this.readOnly;
            var input;

            switch (field.type) {
                case 'note':
                    wrap.appendChild(el('div', {class: 'afb-note afb-note-' + (field.tone || 'info'), text: String(callOr(field.text, [data, this.ctx], ''))}));
                    return;

                case 'textarea':
                case 'text':
                    put(wrap, this._label(field, id));
                    input = el(field.type === 'textarea' ? 'textarea' : 'input', {
                        id: id,
                        class: 'form-control',
                        type: field.type === 'text' ? 'text' : null,
                        rows: field.type === 'textarea' ? String(field.rows || 4) : null,
                        placeholder: field.placeholder || null,
                        maxlength: field.max ? String(field.max) : null,
                        disabled: disabled
                    });
                    input.value = value === undefined || value === null ? '' : String(value);
                    input.addEventListener('input', function () { data[field.key] = input.value; });
                    wrap.appendChild(input);
                    if (field.insertTokens && !disabled) {
                        wrap.appendChild(this._tokens(field.insertTokens, input, function () { data[field.key] = input.value; }));
                    }
                    put(wrap, this._help(field));
                    return;

                case 'number':
                    put(wrap, this._label(field, id));
                    input = el('input', {
                        id: id, class: 'form-control', type: 'number',
                        min: field.min !== undefined ? String(field.min) : null,
                        max: field.max !== undefined ? String(field.max) : null,
                        step: field.step !== undefined ? String(field.step) : null,
                        placeholder: field.placeholder || null,
                        disabled: disabled
                    });
                    input.value = value === undefined || value === null ? '' : String(value);
                    input.addEventListener('input', function () {
                        data[field.key] = input.value === '' ? '' : Number(input.value);
                    });
                    input.addEventListener('change', rerender);
                    wrap.appendChild(field.suffix ? el('div', {class: 'input-group'}, [input, el('span', {class: 'input-group-text', text: field.suffix})]) : input);
                    put(wrap, this._help(field));
                    return;

                case 'select':
                case 'node':
                    put(wrap, this._label(field, id));
                    var options = field.type === 'node' ? this._nodeOptions(field) : this._options(field, data);
                    input = el('select', {id: id, class: 'form-select', disabled: disabled});
                    var placeholder = field.type === 'node' ? (field.placeholder || this.t.pickStep) : field.placeholder;
                    var found = false;
                    if (placeholder) {
                        input.appendChild(el('option', {value: '', text: placeholder}));
                    }
                    options.forEach(function (o, i) {
                        var selected = String(o.value) === String(value === null || value === undefined ? '' : value);
                        found = found || selected;
                        input.appendChild(el('option', {value: String(i), text: o.label}));
                        if (selected) {
                            input.value = String(i);
                        }
                    });
                    if (!found) {
                        input.value = placeholder ? '' : (options.length ? '0' : '');
                        if (!placeholder && options.length && (value === undefined || value === null || value === '')) {
                            data[field.key] = options[0].value;
                        }
                    }
                    input.addEventListener('change', function () {
                        data[field.key] = input.value === '' ? (field.type === 'node' ? '' : null) : options[parseInt(input.value, 10)].value;
                        rerender();
                    });
                    wrap.appendChild(input);
                    put(wrap, this._help(field));
                    return;

                case 'multiselect':
                    put(wrap, this._label(field, null));
                    var picked = Array.isArray(value) ? value.map(String) : [];
                    var choices = this._options(field, data);
                    var box = el('div', {class: 'afb-multi'});
                    if (!choices.length) {
                        box.appendChild(el('div', {class: 'text-secondary small', text: field.emptyText || '-'}));
                    }
                    choices.forEach(function (o) {
                        var cid = randomKey('afbm');
                        var check = el('input', {type: 'checkbox', class: 'form-check-input', id: cid, checked: picked.indexOf(String(o.value)) >= 0, disabled: disabled});
                        check.addEventListener('change', function () {
                            var now = Array.isArray(data[field.key]) ? data[field.key].slice() : [];
                            var pos = now.map(String).indexOf(String(o.value));
                            if (check.checked && pos < 0) {
                                now.push(o.value);
                            } else if (!check.checked && pos >= 0) {
                                now.splice(pos, 1);
                            }
                            data[field.key] = now;
                        });
                        box.appendChild(el('div', {class: 'form-check'}, [check, el('label', {class: 'form-check-label text-dark', for: cid, text: o.label})]));
                    });
                    wrap.appendChild(box);
                    put(wrap, this._help(field));
                    return;

                case 'checkbox':
                    input = el('input', {type: 'checkbox', class: 'form-check-input', id: id, role: 'switch', checked: !!value, disabled: disabled});
                    input.addEventListener('change', function () {
                        data[field.key] = input.checked;
                        rerender();
                    });
                    wrap.appendChild(el('div', {class: 'form-check form-switch'}, [input, el('label', {class: 'form-check-label text-dark', for: id, text: field.label || ''})]));
                    put(wrap, this._help(field));
                    return;

                case 'radio':
                    put(wrap, this._label(field, null));
                    var name = randomKey('afbr');
                    var group = el('div', {class: 'afb-radios'});
                    this._options(field, data).forEach(function (o) {
                        var rid = randomKey('afbo');
                        var radio = el('input', {type: 'radio', class: 'form-check-input', name: name, id: rid, checked: String(o.value) === String(value), disabled: disabled});
                        radio.addEventListener('change', function () {
                            if (radio.checked) {
                                data[field.key] = o.value;
                                rerender();
                            }
                        });
                        group.appendChild(el('label', {class: 'afb-radio' + (String(o.value) === String(value) ? ' afb-radio-on' : ''), for: rid}, [
                            radio,
                            el('span', {class: 'afb-radio-text'}, [
                                el('span', {class: 'afb-radio-label text-dark', text: o.label}),
                                o.help ? el('span', {class: 'afb-radio-help text-secondary', text: o.help}) : null
                            ])
                        ]));
                    });
                    wrap.appendChild(group);
                    put(wrap, this._help(field));
                    return;

                case 'list':
                    this._list(field, data, wrap, rerender);
                    return;

                case 'custom':
                    // (1.5.0) the page draws it
                    if (typeof field.render === 'function') {
                        field.render({wrap: wrap, data: data, ctx: this.ctx, builder: this, disabled: disabled, rerender: rerender, id: id,
                            label: this._label(field, id), help: this._help(field)});
                    }
                    return;
            }
        },

        _tokens: function (tokens, input, after) {
            var bar = el('div', {class: 'afb-tokens'});
            tokens.forEach(function (token) {
                var item = typeof token === 'object' ? token : {label: token, value: token};
                bar.appendChild(el('button', {type: 'button', class: 'afb-token', text: item.label, title: item.value, onclick: function () {
                    var start = input.selectionStart === null || input.selectionStart === undefined ? input.value.length : input.selectionStart;
                    var end = input.selectionEnd === null || input.selectionEnd === undefined ? start : input.selectionEnd;
                    input.value = input.value.slice(0, start) + item.value + input.value.slice(end);
                    input.focus();
                    input.selectionStart = input.selectionEnd = start + item.value.length;
                    after();
                }}));
            });
            return bar;
        },

        _nodeOptions: function (field) {
            var self = this;
            var openId = this.drawer ? this.drawer.node.id : null;
            return this.nodes().filter(function (n) {
                if (n.id === openId) {
                    return false;
                }
                return field.filter ? callOr(field.filter, [n, self], true) : true;
            }).map(function (n) {
                return {value: n.id, label: n.label};
            });
        },

        _list: function (field, data, wrap, rerender) {
            var self = this;
            var disabled = this.readOnly;
            var items = Array.isArray(data[field.key]) ? data[field.key] : [];
            data[field.key] = items;

            put(wrap, this._label(field, null));
            put(wrap, this._help(field));

            var box = el('div', {class: 'afb-list'});
            items.forEach(function (item, i) {
                var card = el('div', {class: 'afb-list-item'});
                var tools = el('div', {class: 'afb-list-tools'});
                if (!disabled) {
                    if (i > 0) {
                        tools.appendChild(el('button', {type: 'button', class: 'btn btn-light btn-sm', title: self.t.moveUp, 'aria-label': self.t.moveUp, onclick: function () {
                            items.splice(i - 1, 0, items.splice(i, 1)[0]);
                            rerender();
                        }}, [icon(self.icons.up)]));
                    }
                    if (i < items.length - 1) {
                        tools.appendChild(el('button', {type: 'button', class: 'btn btn-light btn-sm', title: self.t.moveDown, 'aria-label': self.t.moveDown, onclick: function () {
                            items.splice(i + 1, 0, items.splice(i, 1)[0]);
                            rerender();
                        }}, [icon(self.icons.down)]));
                    }
                    if (!field.min || items.length > field.min) {
                        tools.appendChild(el('button', {type: 'button', class: 'btn btn-light btn-sm text-danger', title: self.t.remove, 'aria-label': self.t.remove, onclick: function () {
                            items.splice(i, 1);
                            rerender();
                        }}, [icon(self.icons.remove)]));
                    }
                }
                card.appendChild(el('div', {class: 'afb-list-head'}, [
                    el('span', {class: 'afb-list-title text-dark', text: (field.itemLabel || '') + ' ' + (i + 1)}),
                    tools
                ]));

                var row = el('div', {class: 'row g-2'});
                (field.fields || []).forEach(function (sub) {
                    var col = Math.max(1, Math.min(12, parseInt(sub.col || 12, 10)));
                    var cell = el('div', {class: 'col-12' + (col < 12 ? ' col-sm-' + col : '')});
                    self._field(Object.assign({}, sub), item, cell, function () {});
                    row.appendChild(cell);
                });
                card.appendChild(row);
                box.appendChild(card);
            });
            wrap.appendChild(box);

            if (!disabled && (!field.max || items.length < field.max)) {
                wrap.appendChild(el('button', {type: 'button', class: 'btn btn-outline-primary btn-sm mt-2', onclick: function () {
                    var item = field.newItem ? callOr(field.newItem, [], {}) : {};
                    if (field.keyField && !item[field.keyField]) {
                        var taken = items.map(function (it) { return String(it[field.keyField]); });
                        var key;
                        do {
                            key = randomKey('b').toLowerCase().slice(0, 7);
                        } while (taken.indexOf(key) >= 0);
                        item[field.keyField] = key;
                    }
                    items.push(item);
                    rerender();
                    var inputs = self.drawer ? self.drawer.form.querySelectorAll('.afb-list-item:last-child input, .afb-list-item:last-child textarea') : [];
                    if (inputs.length) {
                        inputs[0].focus();
                    }
                }}, ['+ ', field.addLabel || this.t.addItem]));
            }
        },

        // ==================== actions (e.g. "Try it") ====================

        _renderActions: function () {
            var self = this;
            var d = this.drawer;
            if (!d) {
                return;
            }
            d.actionsBox.innerHTML = '';
            var actions = callOr(d.kind.actions, [d.draft, d.node, this.ctx, this], []);
            if (!Array.isArray(actions)) {
                return;
            }

            actions.forEach(function (action, i) {
                if (action.showIf && !callOr(action.showIf, [d.draft, self.ctx], true)) {
                    return;
                }
                var state = d.actionState[i] = d.actionState[i] || {input: '', result: null};
                var box = el('div', {class: 'afb-try'});
                box.appendChild(el('div', {class: 'afb-try-title text-dark'}, [icon(action.icon || self.icons.play), ' ', action.label]));
                if (action.help) {
                    box.appendChild(el('div', {class: 'form-text text-body-secondary mt-0 mb-2', text: action.help}));
                }

                var input = null;
                if (action.input) {
                    var iid = randomKey('afbt');
                    if (action.input.label) {
                        box.appendChild(el('label', {class: 'form-label text-dark small mb-1', for: iid, text: action.input.label}));
                    }
                    input = el('textarea', {id: iid, class: 'form-control form-control-sm mb-2', rows: String(action.input.rows || 3), placeholder: action.input.placeholder || null});
                    input.value = state.input;
                    input.addEventListener('input', function () { state.input = input.value; });
                    box.appendChild(input);
                }

                var result = el('div', {class: 'afb-try-result'});
                var button = el('button', {type: 'button', class: 'btn btn-sm btn-outline-primary'}, [icon(action.icon || self.icons.play), ' ', action.label]);
                var show = function () {
                    result.innerHTML = '';
                    if (!state.result) {
                        result.style.display = 'none';
                        return;
                    }
                    result.style.display = '';
                    var r = state.result;
                    result.className = 'afb-try-result' + (r.error ? ' afb-try-error' : '');
                    if (r.title) {
                        result.appendChild(el('div', {class: 'afb-try-result-title text-dark', text: r.title}));
                    }
                    if (r.subject) {
                        result.appendChild(el('div', {class: 'afb-try-subject text-dark'}, [el('strong', {text: 'Subject: '}), r.subject]));
                    }
                    if (r.html && !r.error) {
                        var shown = el('div', {class: 'afb-try-text afb-try-html text-dark'});
                        shown.appendChild(safeHtml(r.html));
                        result.appendChild(shown);
                    } else if (r.text) {
                        result.appendChild(el('div', {class: 'afb-try-text text-dark', text: r.text}));
                    }
                };

                button.addEventListener('click', function () {
                    button.disabled = true;
                    var old = button.innerHTML;
                    button.textContent = self.t.running;
                    var node = {id: d.node.id, kind: d.node.kind, data: copyOf(d.draft)};
                    Promise.resolve()
                        .then(function () { return action.run(node, state.input, self); })
                        .then(function (res) {
                            state.result = typeof res === 'string' ? {text: res} : (res || null);
                        }, function (err) {
                            state.result = {error: true, text: (err && (err.message || err.responseJSON && err.responseJSON.message)) || (typeof err === 'string' ? err : self.t.failed)};
                        })
                        .then(function () {
                            button.disabled = false;
                            button.innerHTML = old;
                            show();
                        });
                });

                box.appendChild(button);
                box.appendChild(result);
                show();
                d.actionsBox.appendChild(box);
            });
        }
    };

    global.AiFlowBuilder = {
        version: VERSION,
        texts: TEXTS,
        create: function (host, options) {
            return new Builder(host, options);
        },
        confirm: function (opts) {
            return modal(opts, TEXTS);
        }
    };
})(window);
