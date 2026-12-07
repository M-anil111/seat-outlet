/* Copy code buttons are wired once for every page in js/main.js. */

/* =====================================================
    ARTIST FILTER
===================================================== */
  
const input = document.getElementById('locationInput');
const results = document.getElementById('locationResults');
const resetBtn = document.getElementById('locationInputReset');
const latEvent = document.getElementById('latEvent');
const lngEvent = document.getElementById('lngEvent');
const sdateEvent = document.getElementById('sdateEvent');
const edateEvent = document.getElementById('edateEvent');
const pidEvent = document.getElementById('pidEvent');
// The list, its footer and its buttons can be replaced when a filter chip refreshes the page body, so they are looked up on use.
const soById = (id) => document.getElementById(id);
const soSpinner = () => soById('btnSpinner') || soById('loadMoreBtn')?.querySelector('.btnSpinner');
// Today as the visitor's own calendar date (toISOString() is UTC and rolls over in the afternoon in the US).
const soTodayIso = () => { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };

function getActiveLocation() {
    const lat = latEvent.value || getCookie('so_lat');
    const lng = lngEvent.value || getCookie('so_lng');

    return (lat && lng) ? { lat, lng } : {};
}

document.addEventListener('DOMContentLoaded', async () => {
    if (input) {
        // Google Maps (about 380 KB) is only needed for place autocomplete, so load it when the
        // visitor first touches the location field instead of on every page view.
        let autocompleteReady = null;
        const ensureAutocomplete = () => autocompleteReady || (autocompleteReady = loadGoogleMapsApi().then(() => {
            initLocationSearch('locationInput', 'event');
            if (input.value.trim() && document.activeElement === input) {
                input.dispatchEvent(new Event('input', { bubbles: true }));   // replay what was typed while Maps loaded
            }
        }));
        ['focus', 'pointerdown', 'touchstart'].forEach((evt) => input.addEventListener(evt, ensureAutocomplete, { once: true, passive: true }));

        const savedLat = getCookie('so_lat');
        const savedLng = getCookie('so_lng');
        const savedLabel = getCookie('so_label');

        if (savedLat && savedLng) {
            latEvent.value = savedLat;
            lngEvent.value = savedLng;

            if (savedLabel) {
                input.value = savedLabel;
                updateHeading(savedLabel);
            }

            updateEventsSection({
                lat: savedLat,
                lng: savedLng,
                startDate: sdateEvent.value,
                endDate: edateEvent.value,
                pid: pidEvent ? pidEvent.value : ''
            });
        }
        
        input.addEventListener('focus', function () {
            if (!this.value.trim()) {
                results.innerHTML = `
                    <div class="current-location">
                        <i class="bi bi-send ms-1 me-2"></i> <span class="ms-4 ps-2" id="useCurrentLocation"> Current location </span>  
                    </div>
                `;
                return;
            }
        });
    }
});
    
if(results) {
    results.addEventListener('click', function (e) {
        if (e.target.id === 'useCurrentLocation') {
            getCurrentLocation();
            return;
        }  
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            results.innerHTML = '';
        }
    });
    document.addEventListener('click', function (e) {
        if (!input || !results) return;
        if (!input.contains(e.target) && !results.contains(e.target)) {
            results.innerHTML = '';
        }
    });
}
    
/* Compact location pill: opens a small box with the city / ZIP field; the pill shows the chosen place. */
function soSetLocLabel(text) {
    document.querySelectorAll('[data-so-loc-label]').forEach(function (el) {
        el.textContent = text ? text : 'Location';
        const chip = el.closest('.so-chip');
        if (chip) chip.classList.toggle('so-chip--on', !!text);
    });
}
(function () {
    const btn = document.querySelector('[data-so-loc-toggle]');
    const pop = document.querySelector('[data-so-loc-pop]');
    if (!btn || !pop) return;
    function close() { pop.hidden = true; btn.setAttribute('aria-expanded', 'false'); }
    btn.addEventListener('click', function (e) {
        e.stopPropagation();
        const open = pop.hidden;
        document.querySelectorAll('.so-dd[open]').forEach(function (d) { d.removeAttribute('open'); });
        pop.hidden = !open;
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) { const f = pop.querySelector('input'); if (f) setTimeout(function () { f.focus(); }, 30); }
    });
    document.addEventListener('click', function (e) {
        if (!pop.hidden && !pop.contains(e.target) && !btn.contains(e.target) && !e.target.closest('.pac-container')) close();
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
    window.soCloseLocPop = close;
})();

/* Date and Sort dropdown pills: choosing a row shows it in the pill and closes the menu. */
document.addEventListener('click', function (e) {
    const row = e.target.closest && e.target.closest('.so-dd .so-pop__row');
    const dd = row && row.closest('.so-dd');
    if (!dd) return;
    const label = dd.querySelector('[data-so-dd-label]');
    if (label) {
        const isDefault = row.hasAttribute('data-label');
        label.textContent = isDefault ? (label.getAttribute('data-default') || row.textContent) : row.textContent;
        dd.querySelector('summary').classList.toggle('so-chip--on', !isDefault);
    }
    dd.removeAttribute('open');
});
document.addEventListener('click', function (e) {
    if (e.target.closest && e.target.closest('.so-dd')) return;
    document.querySelectorAll('.so-dd[open]').forEach(function (d) { d.removeAttribute('open'); });
});

function updateHeading(loc = '') {
    soSetLocLabel(loc);
    const heading = document.getElementById('locationHeading');
    if (!heading) return;
    if (loc) {        
        heading.textContent = `Dates nearest to ${loc} first`;
    } else {
        heading.textContent = '';
    }
}

function updateEventsSection(location) {
    const params = new URLSearchParams();
    if (location.lat)   params.append('lat', location.lat);
    if (location.lng)   params.append('lng', location.lng);
    if (location.startDate)   params.append('startDate', location.startDate);
    if (location.endDate)   params.append('endDate', location.endDate);
    if (location.pid)   params.append('pid', location.pid);
    if (location.when === undefined) location.when = soWhen;
    if (location.when && !location.startDate) params.append('when', location.when);
    if (soSort) params.append('sort', soSort);

    const noResults = soById('location-no-results');
    fetch(`/ajax/load-events.php?${params}`)
    .then(res => { if (!res.ok) throw new Error('HTTP ' + res.status); return res.json(); })
    .then(data => {
        const spinner = soSpinner();
        if (spinner) {
            spinner.classList.add('d-none');
        }

        if (input && input.value !== '') { soSetLocLabel(input.value); if (window.soCloseLocPop) window.soCloseLocPop(); }
        if (input && input.value !== '' && resetBtn) {
            resetBtn.classList.remove('d-none');
            resetBtn.onclick = function () {
                input.value = '';
                this.classList.add('d-none');
                soSetLocLabel('');
                if (noResults) noResults.innerHTML = '';
                const heading = soById('locationHeading');
                if (heading) heading.innerHTML = '';
                latEvent.value = '';
                lngEvent.value = '';
                updateEventsSection({
                    startDate: sdateEvent.value,
                    endDate: edateEvent.value,
                    pid: pidEvent ? pidEvent.value : ''
                });
            };
        }

        const who = (pidEvent && pidEvent.dataset.name) || 'this act';
        const place = (input && input.value) ? input.value : '';
        if (!data.events || data.events.length === 0) {
            if (noResults) {
                noResults.textContent = '';
                var nrStrong = document.createElement('strong');
                nrStrong.textContent = soWhen ? 'No ' + who + ' dates in that time frame' : 'No ' + who + ' dates are on sale right now';
                var nrP = document.createElement('p');
                nrP.textContent = soWhen ? 'Try All dates to see every upcoming date.' : 'Leave your email below and we will tell you when new dates go on sale.';
                noResults.appendChild(nrStrong); noResults.appendChild(nrP);
            }
            return;
        }

        // Nearest first. When the closest date is far from the visitor, say so plainly instead of "no events".
        if (noResults) {
            noResults.textContent = '';
            if (data.scope === 'nearest' && place) {
                var nStrong = document.createElement('strong');
                nStrong.textContent = 'No ' + who + ' dates within 50 miles of ' + place;
                var nP = document.createElement('p');
                nP.textContent = 'The closest is about ' + Number(data.closest).toLocaleString('en-US') + ' miles away. All dates below are listed nearest first.';
                noResults.appendChild(nStrong); noResults.appendChild(nP);
            }
        }
        const list = soById('eventsSection');
        if (!list) return;
        list.innerHTML = '';
        // Filtered results are a different set of rows: the weekend chips no longer apply.
        document.querySelectorAll('[data-so-weekends]').forEach(function (b) { b.hidden = true; });

        soAppendRows(list, data);

        const loaded = data.totalCount;
        const countmsg = loaded === 1 ? ' result' : ' results';
        const rc = soById('results_count');
        if (rc) rc.textContent = Number(loaded).toLocaleString('en-US') + countmsg;
        const tc = soById('totalCount');
        if (tc) tc.textContent = loaded;

        // =========================
        // LOAD MORE BUTTON UPDATE
        // =========================
        const loadMoreBtn = soById('loadMoreBtn');
        const backToTopBtn = soById('backToTopJs');
        if (!loadMoreBtn) return;
        loadMoreBtn.dataset.page = 2;
        loadMoreBtn.dataset.total = data.totalCount;

        const savedParams = {};
        if (location.lat && location.lng) {
            savedParams.geoFilter = `nearby(${location.lat},${location.lng},3000mi)`;
            savedParams.sort = 'distance';
        }
        if (location.startDate && location.endDate) {
            savedParams.filter =
                `date/date ge ${location.startDate} and date/date le ${location.endDate}`;
        } else if (data.params && data.params.filter) {
            savedParams.filter = data.params.filter;   // the server's own window for a quick chip such as "This weekend"
        } else {
            savedParams.filter =
                `country/alphaCode eq 'US' and date/date ge ${soTodayIso()}`;
        }
        if(location.pid) {
            savedParams.performerFilter = `id eq ${location.pid}`;
        }
        // The order and the filter the server actually used (a chosen sort, the "has tickets" rule for price order) carry over.
        if (data.params && data.params.sort) savedParams.sort = data.params.sort;
        if (data.params && data.params.filter) savedParams.filter = data.params.filter;
        loadMoreBtn.dataset.params = JSON.stringify(savedParams);

        // show/hide load more
        if (data.hasMore) {
            loadMoreBtn.classList.remove('d-none');
            loadMoreBtn.disabled = false;
            if (backToTopBtn) backToTopBtn.classList.add('d-none');
        } else {
            loadMoreBtn.classList.add('d-none');
            if (backToTopBtn) backToTopBtn.classList.remove('d-none');
        }
        soSetProgress(list, data.totalCount);
    })
    .catch(err => {
        const spinner = soSpinner();
        if (spinner) {
            spinner.classList.add('d-none');
        }
        if (noResults) noResults.innerHTML = '<strong>Could not load events right now</strong><p>Please check your connection and try again.</p>';
        console.error('Failed to load events', err);
    });
}

document.addEventListener('DOMContentLoaded', () => {
    updateHeading();
});

/* Quick date chips (All dates, Today, This weekend, Next 7 days, Next 30 days) and sort chips (Best match, Soonest, Lowest price) */
let soWhen = '';
let soSort = '';
document.addEventListener('click', function (e) {
    const sortChip = e.target.closest && e.target.closest('[data-so-sort]');
    if (sortChip && pidEvent) {
        soSort = sortChip.getAttribute('data-so-sort') || '';
        document.querySelectorAll('[data-so-sort]').forEach(function (c) {
            const on = c === sortChip;
            c.classList.toggle('is-active', on);
            c.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        updateEventsSection({ lat: latEvent.value || getCookie('so_lat') || '', lng: lngEvent.value || getCookie('so_lng') || '', when: soWhen, pid: pidEvent.value });
        return;
    }
    const chip = e.target.closest && e.target.closest('[data-so-when]');
    if (!chip || !pidEvent) return;
    soWhen = chip.getAttribute('data-so-when') || '';
    document.querySelectorAll('[data-so-when]').forEach(function (c) {
        const on = c === chip;
        c.classList.toggle('is-active', on);
        c.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    if (sdateEvent) sdateEvent.value = '';
    if (edateEvent) edateEvent.value = '';
    updateEventsSection({
        lat: latEvent.value || getCookie('so_lat') || '',
        lng: lngEvent.value || getCookie('so_lng') || '',
        when: soWhen,
        pid: pidEvent.value
    });
});
    
function getCurrentLocation() {
    if (!navigator.geolocation) {
        alert('Geocoding is not supported by your browser');
        return;
    }

    results.innerHTML = '';
    input.value = 'Detecting location...';
    navigator.geolocation.getCurrentPosition(
        position => {
            const lat = position.coords.latitude;
            const lng = position.coords.longitude;            
            getCityState(lat, lng, function(so_cs) {
                input.value = so_cs;
                updateHeading(so_cs);
            }); 
            updateEventsSection({
                lat,
                lng,
                startDate: sdateEvent.value,
                endDate: edateEvent.value,
                pid: pidEvent ? pidEvent.value : ''
            });
        },
        error => {
            input.value = '';
            alert('Unable to access your location');
        },
        {
            enableHighAccuracy: true,
            timeout: 10000
        }
    );
}
    
/* Date Range */
    
let performerSelectedDatesTemp = [];
let selectStart = null;
let selectEnd = null;
   
let picker = null;
// The calendar is built on first use (touch/focus of the field), not on every page view:
// creating it up front cost a few hundred ms of main-thread time on mobile.
function getPicker() {
    if (picker) return picker;
    const el = document.getElementById('performerDatePicker');
    if (!el || typeof flatpickr === 'undefined') return null;   // callers load the library first (soLoadFlatpickr)
    picker = flatpickr(el, {
    mode: "range",
    minDate: "today",
    dateFormat: "Y-m-d",
    altFormat: "M j, Y",
    showMonths: getMonthCount(),
    disableMobile: true,
    clickOpens: true,    
    onChange: function(selectedDates) {
        selectStart = selectedDates[0] || null;
        selectEnd   = selectedDates[1] || null;
        if (selectedDates.length === 2) {
            performerSelectedDatesTemp = selectedDates;
            const startDate = toApiDate(selectStart);
            const endDate   = toApiDate(selectEnd);
            sdateEvent.value = startDate;
            edateEvent.value = endDate;
            updateEventsSection({
                lat: latEvent.value,
                lng: lngEvent.value,
                startDate,
                endDate,
                pid: pidEvent ? pidEvent.value : ''
            });
        }
    },
    onReady: function(selectedDates, dateStr, instance) {
        instance.calendarContainer.classList.add("so-date-picker");
        const footer = document.createElement("div");
        footer.className = "fp-footer";
        footer.innerHTML = `
            <div class="fp-footer-left">
                <button class="fp-reset" id="fp-reset">Reset</button>
            </div>
        `;
        instance.calendarContainer.appendChild(footer);
        footer.querySelector("#fp-reset").addEventListener("click", () => {
            instance.clear();
            instance.close();
            sdateEvent.value = '';
            edateEvent.value = '';
            updateEventsSection({
                lat: latEvent.value,
                lng: lngEvent.value,
                pid: pidEvent ? pidEvent.value : ''
            });
        });
    }
});
    return picker;
}
(function () {
    const el = document.getElementById('performerDatePicker');
    if (!el) return;
    ['pointerdown', 'touchstart', 'focus'].forEach((evt) => el.addEventListener(evt, function () {
        soLoadFlatpickr().then(function () {
            const p = getPicker();
            if (p && document.activeElement === el) p.open();   // the calendar did not exist yet when the visitor tapped
        }).catch(function () {});
    }, { once: true, passive: true }));
})();

window.addEventListener("resize", function () {
    const newMonthCount = getMonthCount();
    if (!picker || !picker.config) return;
    if (picker.config.showMonths !== newMonthCount) {
        picker.set("showMonths", newMonthCount);
        picker.redraw();
    }
});
    
/* =====================================================
    ARTIST FILTER End
===================================================== */

/* =====================================================
    ARTIST EVENTS LOADMORE
===================================================== */
  
// Number of events the rows in a list stand for (a festival card with three days counts three).
function soLoadedEvents(list) {
    let n = 0;
    list.querySelectorAll('.performer-event-item').forEach((row) => { n += parseInt(row.getAttribute('data-so-count') || '1', 10) || 1; });
    return n;
}

function soSetProgress(list, total) {
    const loaded = Math.min(soLoadedEvents(list), total || soLoadedEvents(list));
    const bar = soById('progressBar'), lc = soById('loadedCount'), tc = soById('totalCount');
    if (bar) bar.style.width = (total > 0 ? Math.min(100, (loaded / total) * 100) : 0) + '%';
    if (lc) lc.textContent = loaded;
    if (tc) tc.textContent = total;
}

// Rows come back as ready-made HTML from the server (the same markup as the first page: grouping, escaping, data attributes);
// the browser-side renderEvent() below is only the fallback when a response has no html.
function soAppendRows(list, data) {
    if (data && typeof data.html === 'string' && data.html.trim() !== '') {
        list.insertAdjacentHTML('beforeend', data.html);
    } else {
        (data.events || []).forEach(event => list.insertAdjacentHTML('beforeend', renderEvent(event)));
    }
}

function soLoadMoreError(show) {
    const err = soById('loadMoreError');
    if (err) err.hidden = !show;
}

function soLoadMore(btn, fresh) {
    if (btn.disabled) return;
    const list = soById('eventsSection');
    if (!list) return;
    const page = parseInt(btn.dataset.page, 10) || 1;
    const perPage = btn.dataset.perpage;
    const total = parseInt(btn.dataset.total, 10) || 0;
    const type = btn.dataset.type;
    let params = {};
    try {
        params = JSON.parse(btn.dataset.params || '{}');
    } catch (e) {
        params = {};
    }

    btn.disabled = true;
    btn.setAttribute('aria-busy', 'true');
    soLoadMoreError(false);
    const spinner = soSpinner();
    const label = btn.querySelector('.btn-text');
    const labelWas = label ? label.textContent : '';
    if (label) label.textContent = 'Loading...';
    if (spinner) spinner.classList.remove('d-none');
    const done = () => {
        if (spinner) spinner.classList.add('d-none');
        if (label) label.textContent = labelWas;
        btn.removeAttribute('aria-busy');
    };
    const fetchUrl = `/ajax/load-more-events.php?page=${page}&perPage=${perPage}&params=${encodeURIComponent(JSON.stringify(params))}&type=${type || 'all'}`;
    // One quiet second try after a failed or empty answer: the ticket feed is sometimes slow or throttled for a moment, and a visitor
    // should not have to click twice. After that the page says so, with a "Try again" button (soLoadMoreErrorHtml in inc/listing.php).
    const attemptLoad = (attempt) => fetch(fetchUrl, { cache: (attempt > 0 || fresh) ? 'reload' : 'default' })   // a retry must reach the server, not a stored failure
    .then(res => { if (!res.ok) throw new Error('HTTP ' + res.status); return res.json(); })
    .then(data => {
        const got = (data.events || []).length;
        // An empty page while more events are still promised is a failed load (throttled or degraded API), not the end of the list.
        if (got === 0 && soLoadedEvents(list) < total) throw new Error('empty page');
        done();
        soAppendRows(list, data);
        const back = soById('backToTopJs');
        if (data.hasMore) {
            btn.dataset.page = data.nextPage;
            btn.disabled = false;
        } else {
            btn.classList.add('d-none');
            if (back) back.classList.remove('d-none');
        }
        soSetProgress(list, total);
    })
    .catch(err => {
        if (attempt < 1) { return new Promise(resolve => setTimeout(resolve, 1500)).then(() => attemptLoad(attempt + 1)); }
        done();
        btn.disabled = false;
        soLoadMoreError(true);
        console.warn('More events failed', err);
    });
    attemptLoad(0);
}

document.addEventListener('click', function (e) {
    if (e.target.closest('#backToTopJs')) {
        window.scrollTo({ top: 0, behavior: 'smooth' });
        return;
    }
    const more = e.target.closest('#loadMoreBtn');
    if (more) { soLoadMore(more); return; }
    if (e.target.closest('#loadMoreRetry')) {
        const b = soById('loadMoreBtn');
        if (b) soLoadMore(b, true);
    }
});

// Mirrors renderEventPriceTag()/eventDealInfo() in functions.php so rows
// appended by "More Events" look identical to the server-rendered ones.
function buildPriceTag(event) {
    const info = event && event.pricingInfo ? event.pricingInfo : null;
    const none = '<div class="event-price-tag event-price-tag--none">No tickets listed yet</div>';
    if (!info || !info.lowPrice) return none;
    const low = Number(info.lowPrice.value || 0);
    const formatted = info.lowPrice.text && info.lowPrice.text.formatted ? info.lowPrice.text.formatted : '';
    if (!formatted || low <= 0) return none;
    const avg = info.averagePrice ? Number(info.averagePrice.value || 0) : 0;
    const isDeal = avg > 0 && low <= avg * 0.6;
    const safe = String(formatted).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const tix = event._metadata && event._metadata.ticketCount ? Number(event._metadata.ticketCount) : 0;
    const inv = tix > 0 && tix <= 20 ? '<span class="event-low-inv">Only ' + tix + ' listed</span>' : '';
    return '<div class="event-price-tag">' + (isDeal ? '<span class="event-deal-badge">Deal</span> ' : '') + 'From <strong>' + safe + '</strong>' + inv + '</div>';
}

// Browser-side fallback for a row (the server normally sends the finished HTML, see soAppendRows). Same markup and data
// attributes as inc/listing.php; every API string goes through escHtml.
function renderEvent(event) {
    const escHtml = (v) => String(v ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
    const evtdate = new Date(String(event.date.date).slice(0, 10) + 'T12:00:00');
    const emonth = evtdate.toLocaleString('en-US', { month: 'short' });
    const d = evtdate.getDate();
    const edate = d < 10 ? '0' + d : d;
    const eday = evtdate.toLocaleString('en-US', { weekday: 'short' });
    const year = evtdate.getFullYear();
    let y = '';
    if(year > new Date().getFullYear()) { 
        y = '<div class="month">'+year+'</div>';
    }
    const formattedDate = evtdate.toLocaleDateString('en-US', {
        weekday: 'short',
        month: 'short',
        day: '2-digit'
    });
    const performers = (event.performers || []).filter(p => p && p.name);
    const dataPerformers = performers.map(p => p.name).join('|');
    const so = event.so || {};   // clean addresses computed by the server (no ids in URLs); the name-and-id form is only a fallback
    const dataPerformerSlugs = performers.map(p => p.id ? ((so.performers && so.performers[String(p.id)]) || (normalizeKey(p.name) + '-' + p.id)) : '').join('|');
    const eSlug = so.slug || (normalizeKey(event.text.name) + '-' + event.id);
    const cityName = event.city.text.name + ', ' + event.stateProvince.text.abbr;
    const citySlug = so.city || (normalizeKey(cityName) + '-' + event.city.id);
    const venueSlug = so.venue || (normalizeKey(event.venue.text.name) + '-' + event.venue.id);
    const priceTag = buildPriceTag(event);
    const inStock = priceTag.indexOf('event-price-tag--none') === -1;
    const evName = escHtml(event.text.name), evVenue = escHtml(event.venue.text.name), evCityName = escHtml(cityName);
    const soDay = isNaN(evtdate) ? '' : evtdate.getFullYear() + '-' + ('0' + (evtdate.getMonth() + 1)).slice(-2) + '-' + ('0' + evtdate.getDate()).slice(-2);
    return `
    <div class="d-flex align-items-center justify-content-between performer-event-item"${soDay ? ' data-so-day="' + soDay + '"' : ''}>
        <div class="date-box text-center me-3">
            <div class="month">${emonth.toUpperCase()}</div>
            <div class="day">${edate}</div>
            ${y}
        </div>
        <div class="flex-grow-1 w-50">
            <div class="d-flex align-items-center gap-2">
                <span class="fw-semibold day-weeks">${eday}</span>
                <span class="dot">&middot;</span>
                <span class="time-clock">${escHtml(event.date.text.time)}</span>
                <button type="button" class="bi bi-info-circle text-muted icon-i" aria-label="Details for ${evName}" data-bs-toggle="offcanvas" data-bs-target="#offcanvasRight" aria-controls="offcanvasRight"
                    data-id="${escHtml(event.id)}" data-event-slug="${escHtml(eSlug)}" data-date="${escHtml(formattedDate)}" data-venue="${evVenue}" data-venue-slug="${escHtml(venueSlug)}"
                    data-location="${evCityName}" data-title="${evName}" data-performers="${escHtml(dataPerformers)}" data-performer-slugs="${escHtml(dataPerformerSlugs)}"></button>
            </div>
            <div class="ev-venue"><a href="/venue/${escHtml(venueSlug)}">${evVenue}</a></div>
            <div class="ev-place"><a href="/city/${escHtml(citySlug)}">${evCityName}</a></div>
            <div class="ev-name"><a href="/event/${escHtml(eSlug)}">${evName}<span class="visually-hidden"> tickets, ${escHtml(emonth)} ${d} at ${evVenue}, ${evCityName}</span></a></div>
        </div>
        <div class="ms-3">
            ${priceTag}
            <a href="/event/${escHtml(eSlug)}" class="btn ${inStock ? 'btn-primary' : 'btn-outline-primary'} d-flex align-items-center gap-2" aria-label="${inStock ? 'Buy tickets for' : 'View'} ${evName}">
                <span>${inStock ? 'Buy Tickets' : 'View Event'}</span>
                <i class="bi bi-chevron-right"></i>
            </a>
        </div>
    </div>`;
}
  
/* =====================================================
    ARTIST EVENTS LOADMORE End
===================================================== */
  
/* =====================================================
    ARTIST EVENTS POPUP
===================================================== */
  
document.addEventListener('click', function (e) {
    const icon = e.target.closest('[data-bs-toggle="offcanvas"]');
    if (!icon) return;
  
    const eid = icon.getAttribute('data-id');
    const edate = icon.getAttribute('data-date');
    const evenue = icon.getAttribute('data-venue') || '';
    const elocation = icon.getAttribute('data-location') || '';
    const etitle = icon.getAttribute('data-title') || '';
    const eperformers = icon.getAttribute('data-performers');
    const performerSlugs = icon.getAttribute('data-performer-slugs');
    const names = eperformers ? eperformers.split('|') : [];
    const slugs = performerSlugs ? performerSlugs.split('|') : [];
    // Older rows spell the attribute data-venueSlug (HTML lower-cases it); the shared renderer uses data-venue-slug.
    const venueSlug = icon.getAttribute('data-venue-slug') || icon.getAttribute('data-venueslug') || '';
    
    // Everything from the catalog is placed with textContent, never as markup.
    document.getElementById('offcanvasDate').textContent = edate || '';
    document.getElementById('offcanvasVenue').textContent = evenue;
    document.getElementById('offcanvasLocation').textContent = elocation;
    document.getElementById('offcanvasTitle').textContent = etitle;
    document.getElementById('offcanvasId').href = '/event/' + (icon.getAttribute('data-event-slug') || (normalizeKey(etitle) + '-' + eid));
    const eplist = document.getElementById('offcanvasPerformers');
    eplist.textContent = '';
    names.forEach((name, index) => {
        const slug = slugs[index] || '';
        if (!name.trim()) return;
        const li = document.createElement('li');
        if (slug) {
            const a = document.createElement('a');
            a.href = '/artist/' + slug;
            a.textContent = name.trim();
            li.appendChild(a);
        } else {
            li.textContent = name.trim();
        }
        eplist.appendChild(li);
    });
    const venueLink = document.getElementById('venue-link');
    venueLink.textContent = evenue;
    if (venueSlug) {
        venueLink.href = '/venue/' + venueSlug;
        venueLink.removeAttribute('aria-disabled');
    } else {
        venueLink.removeAttribute('href');
        venueLink.setAttribute('aria-disabled', 'true');
    }
});
  
/* =====================================================
    ARTIST EVENTS POPUP End
===================================================== */
/* Date tile + "Today / Tomorrow / This weekend" pill on every listing row (server rows and rows added by "load more").
   Pure presentation: the date comes from the tile that is already printed (month, day, and the year when it is not this
   year), so there is nothing to keep in sync with the server and nothing is claimed that is not on the row. */
(function () {
  var MONTHS = { JAN: 0, FEB: 1, MAR: 2, APR: 3, MAY: 4, JUN: 5, JUL: 6, AUG: 7, SEP: 8, OCT: 9, NOV: 10, DEC: 11 };

  /* when-label:start (tools/test-date-pill.mjs runs this part on its own)
     The pill for an event day (dt) seen on a day (now), both at local midnight. "This weekend" is the same Friday to Sunday the
     server's "This weekend" chip lists (listingDateRange('weekend') in functions.php): from today on a Friday, Saturday or Sunday,
     else from the coming Friday, to that Sunday. It used to be any Saturday or Sunday 2 to 6 days out, so on a Sunday the next
     Saturday read "This weekend" while the chip listed only that Sunday, and a Friday never did. */
  function whenLabel(dt, now) {
    var days = Math.round((dt - now) / 86400000);
    if (days === 0) return 'Today';
    if (days === 1) return 'Tomorrow';
    if (days < 2) return '';
    var dow = now.getDay();   // 0 = Sunday .. 6 = Saturday
    var toFriday = (dow === 5 || dow === 6 || dow === 0) ? 0 : 5 - dow;
    var toSunday = toFriday + ((7 - ((dow + toFriday) % 7)) % 7);
    return days >= toFriday && days <= toSunday ? 'This weekend' : '';
  }
  /* when-label:end */

  function enhance(row) {
    if (row.getAttribute('data-so-date')) return;
    var box = row.querySelector('.date-box');
    if (!box) return;
    var months = box.querySelectorAll('.month');
    var dayEl = box.querySelector('.day');
    if (!months.length || !dayEl) return;
    var mon = MONTHS[months[0].textContent.trim().toUpperCase().slice(0, 3)];
    var day = parseInt(dayEl.textContent, 10);
    if (mon === undefined || isNaN(day)) return;
    var shownYear = months.length > 1 ? parseInt(months[1].textContent, 10) : 0;
    var now = new Date(); now.setHours(0, 0, 0, 0);
    var year = shownYear || now.getFullYear();
    var dt = new Date(year, mon, day);
    if (!shownYear && dt < now) dt = new Date(year + 1, mon, day);
    row.setAttribute('data-so-date', '1');
    box.insertAdjacentHTML('beforeend', '<div class="wd">' + dt.toLocaleDateString('en-US', { weekday: 'short' }) + '</div>');
    var label = whenLabel(dt, now);
    if (label) {
      var host = row.querySelector('.flex-grow-1');
      if (host) host.insertAdjacentHTML('beforeend', '<div class="so-when"><span class="so-when__pill">' + label + '</span></div>');
    }
  }

  function enhanceAll(scope) { (scope || document).querySelectorAll('.performer-event-item').forEach(enhance); }
  enhanceAll();
  // The list body is also swapped as a whole when a filter chip changes, so watch the container and its subtree.
  var list = document.querySelector('.list-category-bg') || document.getElementById('eventsSection');
  if (list && window.MutationObserver) new MutationObserver(function () { enhanceAll(list); }).observe(list, { childList: true, subtree: true });
})();


/* "Weekend 1 / Weekend 2" chips (multi-day festivals only; the server prints them): show one weekend's dates at a time.
   Without JavaScript every date stays visible. */
(function () {
  var bar = document.querySelector('[data-so-weekends]');
  var list = document.getElementById('eventsSection');
  if (!bar || !list) return;
  var buttons = bar.querySelectorAll('[data-wk]');
  function show(wk) {
    buttons.forEach(function (b) {
      var on = b.getAttribute('data-wk') === wk;
      b.classList.toggle('is-active', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    list.querySelectorAll('.performer-event-item').forEach(function (row) {
      var rw = row.getAttribute('data-wk');
      row.hidden = !!rw && rw !== wk;
    });
  }
  buttons.forEach(function (b) { b.addEventListener('click', function () { show(b.getAttribute('data-wk')); }); });
  show('1');
})();


/* Filter dropdown chips (When, Sort): only one open at a time, closed by a click elsewhere or Escape. */
(function () {
  var all = document.querySelectorAll('.so-filterbar .so-dd');
  if (!all.length) return;
  all.forEach(function (d) {
    d.addEventListener('toggle', function () { if (d.open) all.forEach(function (o) { if (o !== d) o.open = false; }); });
  });
  document.addEventListener('click', function (e) { all.forEach(function (d) { if (d.open && !d.contains(e.target)) d.open = false; }); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') all.forEach(function (d) { d.open = false; }); });
})();


/* Date strip (inc/date-strip.php). Calendar mode: the date field submits as soon as a day is picked, and the chosen pill scrolls
   into view. Events mode (artist pages): the pills are built here from the rows' data-so-day, each with its count; a pill hides
   every row on another day; rows that "More events" adds extend the strip. Without JavaScript the events-mode shell stays hidden. */
(function () {
  document.querySelectorAll('[data-so-dates]').forEach(setupStrip);
  function setupStrip(wrap) {
  var track = wrap.querySelector('[data-so-subs-track]');
  if (!track) return;
  track.classList.add('so-dates--js');
  function track_(name, data) { if (window.soTrack) window.soTrack(name, data); }
  // Brings a pill into view by moving the strip sideways only. It used scrollIntoView({ block: 'nearest' }), which also scrolled the whole
  // page down to the strip whenever the strip sat below the first screen (an artist page jumped about 250 px on load, with no input).
  function reveal(el) {
    if (!el) return;
    var t = track.getBoundingClientRect(), r = el.getBoundingClientRect();
    if (r.left < t.left) track.scrollLeft -= (t.left - r.left) + 8;
    else if (r.right > t.right) track.scrollLeft += (r.right - t.right) + 8;
  }

  if (wrap.getAttribute('data-so-dates') === 'calendar') {
    var pick = wrap.querySelector('[data-so-dates-pick]');
    if (pick) {
      var input = pick.querySelector('input[type=date]');
      if (input) input.addEventListener('change', function () { if (input.value) { track_('date_strip_pick', { strip_mode: 'calendar', strip_day: input.value }); pick.submit(); } });
    }
    wrap.querySelectorAll('a.so-date').forEach(function (a) {
      a.addEventListener('click', function () { track_('date_strip_select', { strip_mode: 'calendar', strip_day: a.classList.contains('so-date--all') ? 'all' : (a.getAttribute('aria-label') || '') }); });
    });
    reveal(wrap.querySelector('.so-date--on'));
    return;
  }

  var list = document.getElementById('eventsSection');
  if (!list) return;
  var MONTHS = { JAN: 0, FEB: 1, MAR: 2, APR: 3, MAY: 4, JUN: 5, JUL: 6, AUG: 7, SEP: 8, OCT: 9, NOV: 10, DEC: 11 };
  var DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'], MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var selected = '';
  var m = /(?:^|[#&])day=(\d{4}-\d{2}-\d{2})/.exec(location.hash || '');
  if (m) selected = m[1];

  // The day a row is on: the server's data-so-day, or (older markup) the month and day printed in its date box.
  function dayOf(row) {
    var d = row.getAttribute('data-so-day');
    if (d) return d;
    var box = row.querySelector('.date-box'); if (!box) return '';
    var months = box.querySelectorAll('.month'), dayEl = box.querySelector('.day');
    if (!months.length || !dayEl) return '';
    var mon = MONTHS[months[0].textContent.trim().toUpperCase().slice(0, 3)], day = parseInt(dayEl.textContent, 10);
    if (mon === undefined || isNaN(day)) return '';
    var now = new Date(); now.setHours(0, 0, 0, 0);
    var year = months.length > 1 ? parseInt(months[1].textContent, 10) : now.getFullYear();
    var dt = new Date(year, mon, day);
    if (months.length < 2 && dt < now) dt = new Date(year + 1, mon, day);
    d = dt.getFullYear() + '-' + ('0' + (dt.getMonth() + 1)).slice(-2) + '-' + ('0' + dt.getDate()).slice(-2);
    row.setAttribute('data-so-day', d);
    return d;
  }
  function rows() { return Array.prototype.slice.call(list.querySelectorAll('.performer-event-item')); }

  function pill(day, count, on) {
    var b = document.createElement('button');
    b.type = 'button'; b.className = 'so-date' + (on ? ' so-date--on' : ''); b.setAttribute('data-day', day); b.setAttribute('aria-pressed', on ? 'true' : 'false'); b.title = count + (count === 1 ? ' event' : ' events');
    var p = day.split('-'), dt = new Date(+p[0], +p[1] - 1, +p[2]);
    var now = new Date(); now.setHours(0, 0, 0, 0);
    var today = dt.getTime() === now.getTime();
    if (today) b.classList.add('so-date--today');
    // The accessible name starts with the words shown on the pill (weekday, day, month), so a voice-control user can say what they see.
    var topText = today ? 'Today' : DAYS[dt.getDay()];
    var dd = ('0' + dt.getDate()).slice(-2);
    var subText = MON[dt.getMonth()] + (dt.getFullYear() !== now.getFullYear() ? ' ' + String(dt.getFullYear()).slice(-2) : '');
    b.setAttribute('aria-label', topText + ' ' + dd + ' ' + subText + ', ' + count + (count === 1 ? ' event' : ' events'));
    b.innerHTML = '<span class="so-date__top">' + topText + '</span> <span class="so-date__num">' + dd + '</span> <span class="so-date__sub">' + subText + '</span>';
    return b;
  }

  function apply() {
    rows().forEach(function (row) { var d = dayOf(row); row.classList.toggle('so-day--off', !!selected && d !== selected); });
    track.querySelectorAll('[data-day]').forEach(function (b) {
      var on = (b.getAttribute('data-day') || '') === selected;
      b.classList.toggle('so-date--on', on); b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    var h = selected ? '#day=' + selected : (location.pathname + location.search);
    try { history.replaceState(null, '', h); } catch (e) { /* file: or sandboxed */ }
  }

  function build() {
    var counts = {}, order = [];
    rows().forEach(function (row) { var d = dayOf(row); if (!d) return; if (!counts[d]) { counts[d] = 0; order.push(d); } counts[d]++; });
    order.sort();
    if (selected && !counts[selected]) selected = '';
    track.innerHTML = '';
    if (order.length < 2) { wrap.hidden = true; apply(); return; }   // one day only: nothing to pick
    var allOn = selected === '';
    var all = document.createElement('button');
    all.type = 'button'; all.className = 'so-date so-date--all' + (allOn ? ' so-date--on' : ''); all.setAttribute('data-day', ''); all.setAttribute('aria-pressed', allOn ? 'true' : 'false');
    var total = rows().length;
    all.setAttribute('aria-label', 'All dates, ' + total + ' events');
    all.innerHTML = '<span class="so-date__top">All</span> <span class="so-date__num"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M8 3v4M16 3v4M3 10h18"/></svg></span> <span class="so-date__sub">Dates</span>';
    track.appendChild(all);
    order.forEach(function (d) { track.appendChild(pill(d, counts[d], d === selected)); });
    // More rows on the server: a last pill loads them (it presses the page's own "More events" button).
    var more = document.getElementById('loadMoreBtn');
    if (more && !more.classList.contains('d-none')) {
      var mb = document.createElement('button');
      mb.type = 'button'; mb.className = 'so-date so-date--more'; mb.setAttribute('data-so-dates-more', '');
      mb.innerHTML = '<span class="so-date__top">More</span><span class="so-date__num">+</span><span class="so-date__sub">Dates</span>';
      mb.addEventListener('click', function () { track_('date_strip_more', { strip_mode: 'events' }); more.click(); });
      track.appendChild(mb);
    }
    wrap.hidden = false;
    apply();
    reveal(track.querySelector('.so-date--on'));
  }

  track.addEventListener('click', function (e) {
    var b = e.target.closest('[data-day]'); if (!b) return;
    selected = b.getAttribute('data-day') || '';
    track_('date_strip_select', { strip_mode: 'events', strip_day: selected || 'all' });
    apply();
  });
  build();
  if (window.MutationObserver) new MutationObserver(function () { build(); }).observe(list, { childList: true });
  }
})();

/* Quick find (right column, inc/side-panel.php): narrows the dates already on the page as you type. It only hides rows (class so-find-hide),
   so the list, the date strip and the load-more button keep working. With nothing typed every row is shown. Rows loaded later by "More events"
   are matched too. Without JavaScript the box is hidden by the page itself. */
(function () {
  var box = document.querySelector('[data-so-find]');
  var list = document.getElementById('eventsSection');
  var hint = document.querySelector('[data-so-find-hint]');
  if (!box || !list) return;
  function rows() { return Array.prototype.slice.call(list.querySelectorAll('.performer-event-item')); }
  function words(s) { return String(s || '').toLowerCase().split(/\s+/).filter(Boolean); }
  function weight(row) { return parseInt(row.getAttribute('data-so-count') || '1', 10) || 1; }
  function textOf(row) {
    // Only what the visitor reads about the event: not screen-reader labels or the button text ("tickets" would match every row).
    var copy = row.cloneNode(true);
    copy.querySelectorAll('.visually-hidden, button, .btn').forEach(function (el) { el.remove(); });
    return (copy.textContent || '').toLowerCase();
  }
  function apply() {
    var q = words(box.value), all = rows(), shown = 0, total = 0;
    all.forEach(function (row) {
      var ok = q.every(function (w) { return textOf(row).indexOf(w) !== -1; });
      row.classList.toggle('so-find-hide', !ok);
      total += weight(row);
      // A match behind the "Show all" cap is not on screen yet: count only rows that are rendered.
      if (ok && row.offsetParent !== null) shown += weight(row);
    });
    if (!hint) return;
    hint.textContent = '';
    if (!q.length) return;
    var more = document.getElementById('loadMoreBtn');
    var moreOnServer = more && !more.classList.contains('d-none');
    hint.appendChild(document.createTextNode(shown === 0 ? 'No dates on this page match. ' : 'Showing ' + shown + ' of ' + total + ' dates on this page. '));
    if (shown === 0 || moreOnServer) {
      var a = document.createElement('a');
      a.href = '/search?keywordHeader=' + encodeURIComponent(box.value.trim());
      a.textContent = 'Search the whole site';
      hint.appendChild(a);
    }
  }
  box.addEventListener('input', apply);
  box.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
  if (window.MutationObserver) new MutationObserver(function () { if (box.value.trim()) apply(); }).observe(list, { childList: true });
})();

/* How soon the next date is (the "Soonest on this page" card and the urgency strip, inc/side-panel.php and inc/page-content.php). Pages are cached, and a
   stored copy can be served for days, so the server prints only the absolute date; this says Today, Tomorrow or In N days for the visitor's own calendar
   day, sets the urgency tone, and hides a card whose date has already passed. Without scripting the absolute date stays, which is never wrong. */
(function () {
  var els = document.querySelectorAll('[data-so-when-date]');
  if (!els.length) return;
  var DAY = 86400000, d0 = new Date(), today = new Date(d0.getFullYear(), d0.getMonth(), d0.getDate());
  Array.prototype.forEach.call(els, function (el) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(el.getAttribute('data-so-when-date') || '');
    if (!m) return;
    var days = Math.round((new Date(+m[1], +m[2] - 1, +m[3]) - today) / DAY);
    if (days < 0) { el.style.display = 'none'; return; }
    var tone = days <= 1 ? 'now' : (days <= 7 ? 'week' : 'later');
    el.className = el.className.replace(/\bso-(next|urgent)--(now|week|later)\b/g, 'so-$1--' + tone);
    var when = el.querySelector('[data-so-when-text]');
    if (when && days <= 30) when.textContent = days === 0 ? 'Today' : (days === 1 ? 'Tomorrow' : 'In ' + days + ' days');
    var cta = el.querySelector('[data-so-cta]');
    if (cta && days <= 1) {
      cta.textContent = days === 0 ? 'Get tickets for today' : 'Get tickets for tomorrow';
      if (cta.hasAttribute('aria-label')) cta.setAttribute('aria-label', cta.textContent);   // the accessible name follows what is shown
    }
  });
})();
