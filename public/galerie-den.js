/* Společný přehled pro desktop a PWA. Výběr dne ani stav přepínačů se neukládá do profilu. */
(function () {
  'use strict';
  const pad = n => String(n).padStart(2, '0');
  const iso = date => [date.getFullYear(), pad(date.getMonth() + 1), pad(date.getDate())].join('-');
  const local = key => new Date(key + 'T12:00:00');
  const dayLabel = d => d.toLocaleDateString('cs-CZ', {day:'numeric', month:'numeric'});
  const weekdays = ['Ne', 'Po', 'Út', 'St', 'Čt', 'Pá', 'So'];
  const endpoint = 'v1/automations';

  // Stejná konvence jako v kalendáři na serveru: 29. únor připadne
  // v nepřestupném roce na poslední únorový den.
  function anniversary(key, year) {
    const [,month,day] = key.split('-').map(Number);
    return new Date(year, month - 1, Math.min(day, new Date(year, month, 0).getDate()));
  }

  function occurs(key, annual, date) {
    return key === date || (annual && key < date && iso(anniversary(key, Number(date.slice(0,4)))) === date);
  }

  // Datum akce je nástěnný čas, nikoli UTC okamžik. Pomocí UTC zde počítáme
  // jen rozdíl čísel na hodinách, aby přesun přes změnu času nezkrátil akci.
  function rescheduled(previous, changes) {
    const next = {...previous, ...changes};
    const start = e => {
      const [hour,minute] = (e.time || '0:00').split(':').map(Number);
      return Date.UTC(e.y,e.m,e.d,hour,minute);
    };
    if (previous.endLocal && start(previous) !== start(next)) {
      const duration = Date.parse(previous.endLocal + 'Z') - start(previous);
      if (Number.isFinite(duration)) next.endLocal = new Date(start(next) + Math.max(0,duration)).toISOString().slice(0,16);
    }
    return next;
  }

  function upcoming(e, now = new Date()) {
    const key = iso(new Date(e.y, e.m, e.d, 12));
    const time = iso(now) + 'T' + pad(now.getHours()) + ':' + pad(now.getMinutes());
    if (!e.time) return (e.endLocal?.slice(0,10) || key) >= iso(now);
    return e.endLocal ? e.endLocal > time : key + 'T' + String(e.time).padStart(5, '0') >= time;
  }

  function agenda(app, mobile) {
    const data = window.GalerieData || {};
    const ready = k => !window.GalerieZeServeru || window.GalerieZeServeru(k);
    const missing = [];
    if (window.GALERIE_API_BASE) {
      if (!ready('CALEV') || !ready('ATASKS')) missing.push('planovani');
      if (!ready('ADIARY')) missing.push('denik');
    }
    const now = new Date();
    const today = iso(now);
    const time = today + 'T' + pad(now.getHours()) + ':' + pad(now.getMinutes());
    const week = Array.from({length:7}, (_, i) => {
      const dt = local(today);
      dt.setDate(dt.getDate() + i);
      return iso(dt);
    });
    const date = week.includes(app._agendaDate) ? app._agendaDate : '';
    const select = key => { app._agendaDate = key; app.forceUpdate(); };
    const go = route => mobile ? app.openRoute(route) : app.setState({ route, appTab:0 });
    const calendar = (key, add = false) => {
      const dt = local(key), y = dt.getFullYear(), m = dt.getMonth(), d = dt.getDate();
      if (mobile) {
        const picked = {calMonth:(y - now.getFullYear()) * 12 + m - now.getMonth(), calSel:key, calDay:d};
        if (add) app.setState({...picked, sheet:'add', addKind:'event', addA:'', addB:''});
        else app.push('kalendar', picked);
      } else {
        const evDlg = add ? {mode:'new', id:null, t:'', date:key, time:'', kind:'jine', who:'spolu', remind:'', repeat:'', album:'', photos:[], note:''} : null;
        app.setState({route:'calendar', calYear:y, calMonth:m, calDay:d, calView:'month', evDlg});
      }
    };
    const entries = [];
    function add(key, title, type, label, icon, open, when = '') {
      if (!title || !week.includes(key)) return;
      const dt = local(key);
      entries.push({key, title, label, icon:'ph-duotone ' + icon, cls:'duo-entry duo-' + type, open,
        stamp:key === today ? 'Dnes' : weekdays[dt.getDay()] + ' ' + dt.getDate() + '.',
        when, order:key + (when || '00:00')});
    }
    const doneMap = app.state.evDoneMap || {};
    if (ready('CALEV') || (!mobile && app.state.evList)) {
      for (const e of (mobile ? data.CALEV || [] : app.events())) {
        if (doneMap[e.id] ?? e.done) continue;
        const key = iso(new Date(e.y, e.m, e.d, 12));
        const start = e.time ? String(e.time).padStart(5, '0') : '';
        if (!upcoming(e, now)) continue;
        const active = key < today || (key === today && start && key + 'T' + start <= time);
        add(active ? today : key, e.t, 'event', active ? 'Právě probíhá' : 'Kalendář', 'ph-calendar-blank', () => calendar(key), active ? '' : start);
      }
    }
    if (ready('ATASKS') || (!mobile && app.state.xBoard?.all)) {
      const task = (title, due, done) => {
        if (!done) add(due, title, 'task', 'Termín úkolu', 'ph-check-square', () => go('x-plan'));
      };
      if (mobile) {
        for (const group of data.ATASKS?.all || []) for (const t of group[1]) task(t[0],t[5],t[3]);
      } else {
        for (const col of app.boardOf('all')) for (const t of col.items) task(t.t,t.due,t.on || col.done);
      }
    }
    if (ready('ADIARY')) {
      for (const [,title,,,key,annual,personal] of data.ADIARY?.ms || []) {
        if (!key || personal) continue;
        const next = annual ? week.find(k => occurs(key, annual, k)) : key;
        add(next, title, 'anniversary', 'Výročí', 'ph-heart', () => go('x-milniky'));
      }
    }
    const rows = entries.filter(row => !date || row.key === date).sort((a,b) => a.order.localeCompare(b.order));
    const days = week.map(key => {
      const dt = local(key);
      const n = entries.filter(row => row.key === key).length;
      return {day:weekdays[dt.getDay()], num:dt.getDate(), title:dayLabel(dt) + ' • Počet položek: ' + n,
        cls:'duo-day' + (key === date ? ' selected' : key === today ? ' today' : '') + (n ? ' marked' : ''),
        selected:key === date, choose:() => select(key === date ? '' : key)};
    });
    const loading = missing.length && (window.GalerieNacita > 0 || app._agendaLoading);
    return {days, rows, empty:!rows.length && !missing.length, filtered:!!date, reset:() => select(''),
      status:!missing.length ? '' : loading ? 'Načítám přehled…' : 'Část přehledu není dostupná.',
      canRetry:!!(missing.length && !loading && window.GalerieObnovit),
      retry:async () => {
        if (app._agendaLoading || app.state.appLocked) return;
        app._agendaLoading = true;
        app.forceUpdate();
        try {
          await Promise.allSettled(missing.map(k => window.GalerieObnovit(k)));
        } finally {
          app._agendaLoading = false;
          app.forceUpdate();
        }
      },
      range:date ? dayLabel(local(date)) : dayLabel(now) + ' – ' + dayLabel(local(week[6])),
      show:() => calendar(date || today), add:() => calendar(date || today,true),
      tasks:() => go('x-plan'), rules:() => go('x-pravidla')};
  }

  // Obnovit přehled i při přechodu přes půlnoc. S každým vstupem do pravidel
  // znovu načíst server; po odchodu ani změně účtu už odpověď nepoužít.
  function sync(app, mobile) {
    const route = mobile ? app.currentRoute() : app.state.route;
    const home = !app.state.appLocked && route === 'home';
    if (home && !app._agendaTimer) {
      app._agendaTimer = setInterval(() => app.forceUpdate(), 60000);
    } else if (!home && app._agendaTimer) {
      clearInterval(app._agendaTimer);
      app._agendaTimer = null;
    }
    if (route !== 'x-pravidla' || app.state.appLocked || window.GalerieApi?.mode !== 'http') {
      app._scheduler = null;
      return;
    }
    if (!app._scheduler || !app._scheduler.current()) load(app);
  }

  function dispose(app) {
    clearInterval(app._agendaTimer);
    app._scheduler = null;
  }

  async function load(app) {
    const api = window.GalerieApi;
    const token = window.GALERIE_API_TOKEN;
    const owner = window.GALERIE_USER?.id;
    const state = app._scheduler = {
      current:() => app._scheduler === state && token === window.GALERIE_API_TOKEN && owner === window.GALERIE_USER?.id,
      busy:'loading', items:[], error:'', notice:''
    };
    app.forceUpdate();
    try {
      const result = await api.get(endpoint);
      if (!result?.space?.id || !Array.isArray(result.automations)) throw new Error();
      state.id = result.space.id;
      state.items = result.automations;
    } catch (e) {
      state.error = e.status === 404 ? 'K nastavení má přístup jen dvojice.' : 'Nastavení se nepodařilo načíst. Zkontrolujte připojení a zkuste to znovu.';
    } finally {
      state.busy = '';
      if (state.current()) app.forceUpdate();
    }
  }

  async function toggle(app, state, item) {
    if (state.busy || !state.current()) return;
    state.busy = item.key;
    state.error = state.notice = '';
    app.forceUpdate();
    try {
      const result = await window.GalerieApi.patch(endpoint + '/' + encodeURIComponent(item.key), {
        gallery_space_id:state.id, enabled:!item.enabled
      });
      if (result?.automation?.key !== item.key || typeof result.automation.enabled !== 'boolean') throw new Error();
      state.items = state.items.map(r => r.key === item.key ? result.automation : r);
      state.notice = 'Uloženo pro oba.';
    } catch {
      state.error = 'Uložení se nepotvrdilo. Obnovte stav automatizací.';
    } finally {
      state.busy = '';
      if (state.current()) app.forceUpdate();
    }
  }

  function automations(app) {
    const state = app._scheduler;
    if (!state?.current() || app.state.appLocked) return {show:false, items:[]};
    return {
      show:true, error:state.error, notice:state.busy === 'loading' ? 'Načítám nastavení…' : state.notice,
      busy:!!state.busy, refresh:() => { if (!state.busy && state.current()) load(app); },
      items:state.items.map(item => {
        const last = item.last_run_at ? new Date(item.last_run_at) : null;
        return {
          title:item.title, description:item.description, schedule:item.schedule,
          last:last && !isNaN(last) ? 'Naposledy ' + last.toLocaleString('cs-CZ',{dateStyle:'short',timeStyle:'short'}) : 'Zatím bez záznamu o spuštění',
          enabled:item.enabled, cls:'duo-switch' + (item.enabled ? ' enabled' : ''),
          label:state.busy === item.key ? 'Ukládám…' : item.enabled ? 'Zapnuto' : 'Vypnuto',
          toggle:() => toggle(app, state, item)
        };
      })
    };
  }

  window.GalerieDen = {agenda, upcoming, rescheduled, anniversary, occurs, sync, dispose, automations};
})();
