const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

const ISO_DATE_RE = /^(\d{4})-(\d{2})-(\d{2})$/;
const DISPLAY_DATE_RE = /^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/;

const pad2 = (num) => String(num).padStart(2, '0');

const formatIsoParts = (year, monthOneBased, day) => {
    return `${String(year).padStart(4, '0')}-${pad2(monthOneBased)}-${pad2(day)}`;
};

const isValidCalendarParts = (year, monthOneBased, day) => {
    if (year < 1900 || year > 2199 || monthOneBased < 1 || monthOneBased > 12 || day < 1 || day > 31) {
        return false;
    }

    const dt = new Date(year, monthOneBased - 1, day);

    return dt.getFullYear() === year && dt.getMonth() === monthOneBased - 1 && dt.getDate() === day;
};

const registerDatePicker = () => {
    if (! window.Alpine) {
        return;
    }

    window.Alpine.data('edutechDatePicker', () => ({
        value: '',
        typedText: '',
        isOpen: false,
        viewYear: 2026,
        viewMonth: 0,
        minDate: '',
        maxDate: '',
        minYear: null,
        readonlyFlag: false,
        disabledFlag: false,
        requiredFlag: false,
        todayIso: '',
        invalidMessage: '',
        supportsPopover: typeof HTMLElement !== 'undefined' && typeof HTMLElement.prototype.showPopover === 'function',
        _observer: null,

        months: MONTHS,

        init() {
            this.readHostAttributes();
            this.resetInitialViewMonth();

            this.$nextTick(() => {
                this.syncFromValue(this.value);
            });

            this.$watch('value', (next) => {
                this.syncFromValue(next);
            });

            this._observer = new MutationObserver(() => {
                this.readHostAttributes();

                if ((this.readonlyFlag || this.disabledFlag) && this.isOpen) {
                    this.close();
                }
            });

            this._observer.observe(this.$refs.root, {
                attributes: true,
                attributeFilter: ['data-min', 'data-max', 'data-min-year', 'data-readonly', 'data-disabled', 'data-required', 'data-today'],
            });
        },

        destroy() {
            this._observer?.disconnect();
            this._observer = null;
            this.close();
        },

        readHostAttributes() {
            const ds = this.$refs.root?.dataset ?? {};
            this.minDate = typeof ds.min === 'string' && ISO_DATE_RE.test(ds.min) ? ds.min : '';
            this.maxDate = typeof ds.max === 'string' && ISO_DATE_RE.test(ds.max) ? ds.max : '';
            this.minYear = typeof ds.minYear === 'string' && /^\d{4}$/.test(ds.minYear) ? Number(ds.minYear) : null;
            this.readonlyFlag = ds.readonly === 'true';
            this.disabledFlag = ds.disabled === 'true';
            this.requiredFlag = ds.required === 'true';

            if (typeof ds.today === 'string' && ISO_DATE_RE.test(ds.today)) {
                this.todayIso = ds.today;
            } else {
                const now = new Date();
                this.todayIso = formatIsoParts(now.getFullYear(), now.getMonth() + 1, now.getDate());
            }
        },

        syncFromValue(next) {
            const normalized = typeof next === 'string' ? next.trim() : '';
            this.typedText = this.formatDisplay(normalized);

            const match = ISO_DATE_RE.exec(normalized);
            if (match) {
                this.viewYear = Number(match[1]);
                this.viewMonth = Number(match[2]) - 1;
            } else if (normalized === '') {
                this.resetInitialViewMonth();
            }
        },

        resetInitialViewMonth() {
            const anchor = this.initialAnchorIso();
            const match = ISO_DATE_RE.exec(anchor);
            if (match) {
                this.viewYear = Number(match[1]);
                this.viewMonth = Number(match[2]) - 1;
            }
        },

        initialAnchorIso() {
            const today = this.todayIso || '2026-01-01';

            if (this.isWithinBounds(today)) {
                return today;
            }

            if (this.minDate !== '' && today < this.minDate) {
                return this.minDate;
            }

            if (this.maxDate !== '' && today > this.maxDate) {
                return this.maxDate;
            }

            return today;
        },

        formatDisplay(iso) {
            const match = ISO_DATE_RE.exec(typeof iso === 'string' ? iso.trim() : '');
            if (! match) {
                return '';
            }

            return `${match[3]}/${match[2]}/${match[1]}`;
        },

        parseTyped(raw) {
            const trimmed = typeof raw === 'string' ? raw.trim() : '';

            if (trimmed === '') {
                return '';
            }

            let year;
            let month;
            let day;

            const dmy = DISPLAY_DATE_RE.exec(trimmed);
            if (dmy) {
                day = Number(dmy[1]);
                month = Number(dmy[2]);
                year = Number(dmy[3]);
            } else {
                const iso = ISO_DATE_RE.exec(trimmed);
                if (! iso) {
                    return null;
                }
                year = Number(iso[1]);
                month = Number(iso[2]);
                day = Number(iso[3]);
            }

            if (! isValidCalendarParts(year, month, day)) {
                return null;
            }

            const candidate = formatIsoParts(year, month, day);

            return this.isWithinBounds(candidate) ? candidate : null;
        },

        commitTyped() {
            if (this.readonlyFlag || this.disabledFlag) {
                this.typedText = this.formatDisplay(this.value);

                return;
            }

            const parsed = this.parseTyped(this.typedText);

            if (parsed === null) {
                const ds = this.$refs.root?.dataset ?? {};
                this.invalidMessage = typeof ds.invalidMessage === 'string' && ds.invalidMessage !== ''
                    ? ds.invalidMessage
                    : 'Please enter a valid date within the allowed range.';
                this.typedText = this.formatDisplay(this.value);

                return;
            }

            this.invalidMessage = '';
            this.value = parsed;
            this.syncFromValue(parsed);
        },

        isWithinBounds(iso) {
            if (! ISO_DATE_RE.test(iso)) {
                return false;
            }

            if (this.minDate !== '' && iso < this.minDate) {
                return false;
            }

            if (this.maxDate !== '' && iso > this.maxDate) {
                return false;
            }

            return true;
        },

        yearOptions() {
            const minY = this.minDate !== '' ? Number(this.minDate.slice(0, 4)) : this.minYear;
            const maxY = this.maxDate !== '' ? Number(this.maxDate.slice(0, 4)) : null;
            const todayYear = Number((this.todayIso || '2026-01-01').slice(0, 4));

            let start = minY !== null ? minY : Math.min(1950, this.viewYear, todayYear);
            let end = maxY !== null ? maxY : Math.max(2100, this.viewYear, todayYear);

            if (this.viewYear < start) {
                start = this.viewYear;
            }

            if (this.viewYear > end) {
                end = this.viewYear;
            }

            if (start > end) {
                [start, end] = [end, start];
            }

            const years = [];
            for (let y = start; y <= end; y++) {
                years.push(y);
            }

            return years;
        },

        cells() {
            const year = this.viewYear;
            const month = this.viewMonth;
            const firstWeekday = new Date(year, month, 1).getDay();
            const daysInMonth = new Date(year, month + 1, 0).getDate();
            const daysInPrevMonth = new Date(year, month, 0).getDate();

            const prevYear = month === 0 ? year - 1 : year;
            const prevMonth = month === 0 ? 11 : month - 1;
            const nextYear = month === 11 ? year + 1 : year;
            const nextMonth = month === 11 ? 0 : month + 1;

            const result = [];

            for (let i = 0; i < 42; i++) {
                const offset = i - firstWeekday + 1;
                let cellYear = year;
                let cellMonth = month;
                let cellDay = offset;
                let inCurrentMonth = true;

                if (offset <= 0) {
                    cellYear = prevYear;
                    cellMonth = prevMonth;
                    cellDay = daysInPrevMonth + offset;
                    inCurrentMonth = false;
                } else if (offset > daysInMonth) {
                    cellYear = nextYear;
                    cellMonth = nextMonth;
                    cellDay = offset - daysInMonth;
                    inCurrentMonth = false;
                }

                const iso = formatIsoParts(cellYear, cellMonth + 1, cellDay);

                result.push({
                    iso,
                    day: cellDay,
                    inCurrentMonth,
                    isSelected: iso === this.value,
                    isToday: iso === this.todayIso,
                    isDisabled: ! this.isWithinBounds(iso),
                });
            }

            return result;
        },

        prevMonth() {
            if (this.viewMonth === 0) {
                this.viewMonth = 11;
                this.viewYear -= 1;
            } else {
                this.viewMonth -= 1;
            }
        },

        nextMonth() {
            if (this.viewMonth === 11) {
                this.viewMonth = 0;
                this.viewYear += 1;
            } else {
                this.viewMonth += 1;
            }
        },

        selectDate(iso) {
            if (this.readonlyFlag || this.disabledFlag || ! this.isWithinBounds(iso)) {
                return;
            }

            this.invalidMessage = '';
            this.value = iso;
            this.syncFromValue(iso);
            this.close();
        },

        selectToday() {
            if (! this.isWithinBounds(this.todayIso)) {
                return;
            }

            this.selectDate(this.todayIso);
        },

        clearDate() {
            if (this.readonlyFlag || this.disabledFlag || this.requiredFlag) {
                return;
            }

            this.invalidMessage = '';
            this.value = '';
            this.typedText = '';
            this.resetInitialViewMonth();
            this.close();
        },

        open() {
            if (this.readonlyFlag || this.disabledFlag || this.isOpen) {
                return;
            }

            this.readHostAttributes();

            if (! ISO_DATE_RE.test(typeof this.value === 'string' ? this.value.trim() : '')) {
                this.resetInitialViewMonth();
            }

            this.isOpen = true;

            const panel = this.$refs.panel;
            if (panel && this.supportsPopover) {
                try {
                    if (! panel.matches(':popover-open')) {
                        panel.showPopover();
                    }
                } catch {
                    // Fallback when popover is unsupported in test environment.
                }
            }

            this.$nextTick(() => {
                this.positionPanel();
            });
        },

        close() {
            if (! this.isOpen) {
                return;
            }

            this.isOpen = false;

            const panel = this.$refs.panel;
            if (panel && this.supportsPopover) {
                try {
                    if (panel.matches(':popover-open')) {
                        panel.hidePopover();
                    }
                } catch {
                    // Ignore when element was detached during Livewire modal teardown.
                }
            }
        },

        toggle() {
            if (this.isOpen) {
                this.close();
            } else {
                this.open();
            }
        },

        positionPanel() {
            const trigger = this.$refs.triggerWrap;
            const panel = this.$refs.panel;

            if (! trigger || ! panel || ! this.isOpen) {
                return;
            }

            const rect = trigger.getBoundingClientRect();
            const panelWidth = panel.offsetWidth || 288;
            const panelHeight = panel.offsetHeight || 320;
            const margin = 6;

            let top = rect.bottom + margin;
            if (top + panelHeight > window.innerHeight - 8 && rect.top - margin - panelHeight >= 8) {
                top = rect.top - margin - panelHeight;
            }

            const left = Math.max(8, Math.min(rect.left, window.innerWidth - panelWidth - 8));

            panel.style.top = `${Math.round(top)}px`;
            panel.style.left = `${Math.round(left)}px`;
        },
    }));
};

/** Pixels the mouse must move before a press counts as a drag rather than a tab click. */
const DRAG_SCROLL_THRESHOLD_PX = 5;

/**
 * Let a mouse drag a horizontally scrollable tab bar left and right; touch and trackpads scroll it natively.
 *
 * Put x-data="edutechDragScroll" on the element that wraps a [data-flux-navbar] (or on the scroller itself).
 * A drag never activates the tab it started on.
 */
const registerDragScroll = () => {
    if (! window.Alpine) {
        return;
    }

    window.Alpine.data('edutechDragScroll', () => ({
        scroller: null,
        isPointerDown: false,
        isDragging: false,
        startX: 0,
        startScrollLeft: 0,
        listeners: [],

        init() {
            this.scroller = this.$el.querySelector('[data-flux-navbar]') ?? this.$el;

            this.listen(this.scroller, 'pointerdown', (event) => this.start(event));
            this.listen(window, 'pointermove', (event) => this.move(event));
            this.listen(window, 'pointerup', () => this.end());
            this.listen(window, 'pointercancel', () => this.end());
            this.listen(this.scroller, 'dragstart', (event) => event.preventDefault());
            // Capture phase, so a finished drag is swallowed before the tab's own click handler runs.
            this.listen(this.scroller, 'click', (event) => this.suppressClickAfterDrag(event), true);
        },

        destroy() {
            this.listeners.forEach(([target, type, handler, capture]) => target.removeEventListener(type, handler, capture));
            this.listeners = [];
        },

        listen(target, type, handler, capture = false) {
            target.addEventListener(type, handler, capture);
            this.listeners.push([target, type, handler, capture]);
        },

        start(event) {
            this.isDragging = false;

            if (event.pointerType !== 'mouse' || event.button !== 0 || this.scroller.scrollWidth <= this.scroller.clientWidth) {
                return;
            }

            this.isPointerDown = true;
            this.startX = event.clientX;
            this.startScrollLeft = this.scroller.scrollLeft;
        },

        move(event) {
            if (! this.isPointerDown) {
                return;
            }

            const distance = event.clientX - this.startX;

            if (! this.isDragging && Math.abs(distance) < DRAG_SCROLL_THRESHOLD_PX) {
                return;
            }

            this.isDragging = true;
            this.scroller.scrollLeft = this.startScrollLeft - distance;
        },

        end() {
            this.isPointerDown = false;
        },

        suppressClickAfterDrag(event) {
            if (! this.isDragging) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();
            this.isDragging = false;
        },
    }));
};

/** Scroll areas a mouse can drag sideways: every Flux table, plus any custom scroll box marked data-drag-scroll. */
const DRAG_SCROLL_AREA_SELECTOR = 'ui-table-scroll-area, [data-drag-scroll]';

/** Pressing inside these never starts a drag, so typing, picking, and selecting text keep working. */
const DRAG_SCROLL_IGNORE_SELECTOR = 'input, textarea, select, option, [contenteditable="true"], [data-flux-select], [data-flux-input], dialog, [popover]';

/**
 * Let a mouse drag any horizontally scrollable table left and right, like the tab bars; touch and trackpads scroll natively.
 *
 * One set of document listeners serves every table, including ones Livewire adds later, so no markup needs x-data.
 * A drag never activates the link or button it started on.
 */
const registerTableDragScroll = () => {
    if (window.edutechTableDragScrollRegistered) {
        return;
    }

    window.edutechTableDragScrollRegistered = true;

    const state = { scroller: null, isDragging: false, startX: 0, startScrollLeft: 0 };

    document.addEventListener('pointerdown', (event) => {
        state.isDragging = false;
        state.scroller = null;

        if (event.pointerType !== 'mouse' || event.button !== 0 || ! (event.target instanceof Element)) {
            return;
        }

        const scroller = event.target.closest(DRAG_SCROLL_AREA_SELECTOR);

        if (! scroller || scroller.scrollWidth <= scroller.clientWidth || event.target.closest(DRAG_SCROLL_IGNORE_SELECTOR)) {
            return;
        }

        state.scroller = scroller;
        state.startX = event.clientX;
        state.startScrollLeft = scroller.scrollLeft;
    });

    window.addEventListener('pointermove', (event) => {
        if (! state.scroller) {
            return;
        }

        const distance = event.clientX - state.startX;

        if (! state.isDragging && Math.abs(distance) < DRAG_SCROLL_THRESHOLD_PX) {
            return;
        }

        if (! state.isDragging) {
            state.isDragging = true;
            state.scroller.classList.add('is-drag-scrolling');
            window.getSelection()?.removeAllRanges();
        }

        state.scroller.scrollLeft = state.startScrollLeft - distance;
    });

    const endDrag = () => {
        state.scroller?.classList.remove('is-drag-scrolling');
        state.scroller = null;
    };

    window.addEventListener('pointerup', endDrag);
    window.addEventListener('pointercancel', endDrag);

    document.addEventListener('dragstart', (event) => {
        if (event.target instanceof Element && event.target.closest(DRAG_SCROLL_AREA_SELECTOR) && ! event.target.closest(DRAG_SCROLL_IGNORE_SELECTOR)) {
            event.preventDefault();
        }
    });

    // Capture phase, so a finished drag is swallowed before a row link or button handles the click.
    document.addEventListener('click', (event) => {
        if (! state.isDragging) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        state.isDragging = false;
    }, true);
};

const registerAlpineComponents = () => {
    registerDatePicker();
    registerDragScroll();
};

registerTableDragScroll();

if (window.Alpine) {
    registerAlpineComponents();
} else {
    document.addEventListener('alpine:init', registerAlpineComponents, { once: true });
}
