/* Serplio – block editor sidebar (no build step required). */
(function (wp) {
  'use strict';
  if (!wp || !wp.plugins || !wp.element) { return; }
  var el = wp.element.createElement, useState = wp.element.useState, useEffect = wp.element.useEffect;
  var __ = wp.i18n.__;
  var C = wp.components, useSelect = wp.data.useSelect, apiFetch = wp.apiFetch;
  var editor = wp.editor && wp.editor.PluginSidebar ? wp.editor : wp.editPost;
  var PluginSidebar = editor.PluginSidebar, PluginSidebarMoreMenuItem = editor.PluginSidebarMoreMenuItem;

  function Sidebar() {
    var postId = useSelect(function (s) { return s('core/editor').getCurrentPostId(); }, []);
    var isSaving = useSelect(function (s) { return s('core/editor').isSavingPost(); }, []);
    var st = useState(null), data = st[0], setData = st[1];
    var er = useState(''), error = er[0], setError = er[1];
    var sg = useState(null), sug = sg[0], setSug = sg[1];
    var bz = useState(false), busy = bz[0], setBusy = bz[1];
    var ms = useState(''), msg = ms[0], setMsg = ms[1];

    function load() {
      if (!postId) { return; }
      setError('');
      apiFetch({ path: '/aisrm/v1/post/' + postId + '/analysis' }).then(setData).catch(function (e) { setError(e.message || 'Error'); });
    }
    useEffect(load, [postId]);
    useEffect(function () { if (!isSaving && data) { load(); } }, [isSaving]);

    function suggest() {
      setBusy(true); setMsg('');
      apiFetch({ path: '/aisrm/v1/post/' + postId + '/suggest', method: 'POST' })
        .then(function (r) { setSug(r); })
        .catch(function (e) { setMsg(e.message || 'Error'); })
        .finally(function () { setBusy(false); });
    }
    function apply() {
      setBusy(true);
      apiFetch({ path: '/aisrm/v1/post/' + postId + '/apply', method: 'POST', data: { seo_title: sug.seo_title, meta_description: sug.meta_description, focus_keyword: sug.focus_keyword } })
        .then(function () { setMsg(__('Saved to Rank Math (can be rolled back in Changes & History). Reload the editor to see it in the Rank Math panel.', 'serplio')); load(); })
        .catch(function (e) { setMsg(e.message || 'Error'); })
        .finally(function () { setBusy(false); });
    }
    function field(key, label, area) {
      return el(area ? C.TextareaControl : C.TextControl, {
        label: label + ' (' + String(sug[key] || '').length + ')',
        value: sug[key] || '',
        onChange: function (v) { var n = Object.assign({}, sug); n[key] = v; setSug(n); }
      });
    }

    var body = [];
    if (error) { body.push(el(C.Notice, { status: 'error', isDismissible: false, key: 'e' }, error)); }
    if (!data && !error) { body.push(el(C.Spinner, { key: 's' })); }
    if (data) {
      body.push(el(C.PanelBody, { title: __('On-page score', 'serplio') + ': ' + data.score + '/100', initialOpen: true, key: 'score' },
        el('ul', { className: 'aisrm-ed-checks' }, data.checks.map(function (c, i) {
          return el('li', { key: i, style: { color: c.ok ? '#16a34a' : (c.level === 'error' ? '#dc2626' : '#b45309'), marginBottom: '4px' } }, (c.ok ? '✓ ' : '• ') + c.label);
        }))
      ));
      var g = data.gsc;
      body.push(el(C.PanelBody, { title: __('Google queries (28 days)', 'serplio'), initialOpen: false, key: 'gsc' },
        !g ? el('p', null, __('Search Console not connected or post not published.', 'serplio')) :
          g.error ? el(C.Notice, { status: 'warning', isDismissible: false }, g.error) :
            !g.rows.length ? el('p', null, __('No Search Console data for this URL yet.', 'serplio')) :
              el('table', { style: { width: '100%', fontSize: '12px' } }, el('tbody', null, g.rows.map(function (r, i) {
                return el('tr', { key: i }, el('td', null, r.query), el('td', null, r.clicks), el('td', null, r.position));
              })))
      ));
      body.push(el(C.PanelBody, { title: __('Internal link ideas', 'serplio'), initialOpen: false, key: 'links' },
        !data.links.length ? el('p', null, __('No natural anchors found.', 'serplio')) :
          el('ul', null, data.links.map(function (l, i) { return el('li', { key: i }, '"' + l.anchor + '" → ' + l.title); }))
      ));
      body.push(el(C.PanelBody, { title: __('AI SEO suggestions', 'serplio'), initialOpen: true, key: 'ai' },
        !data.ai_ready ? el('p', null, __('Set up an AI provider in WordPress or add an OpenAI key in Serplio → Settings.', 'serplio')) :
          el('div', null,
            el(C.Button, { variant: 'secondary', isBusy: busy, disabled: busy, onClick: suggest }, __('Generate suggestions', 'serplio')),
            sug && el('div', { style: { marginTop: '12px' } },
              field('seo_title', __('SEO title', 'serplio')),
              field('meta_description', __('Meta description', 'serplio'), true),
              field('focus_keyword', __('Focus keyword', 'serplio')),
              sug.search_intent && el('p', null, __('Intent', 'serplio') + ': ' + sug.search_intent),
              el(C.Button, { variant: 'primary', isBusy: busy, disabled: busy, onClick: apply }, __('Approve & save', 'serplio'))
            ),
            msg && el('p', { style: { marginTop: '8px' } }, msg)
          )
      ));
    }
    return el(wp.element.Fragment, null,
      el(PluginSidebarMoreMenuItem, { target: 'aisrm-sidebar' }, 'Serplio'),
      el(PluginSidebar, { name: 'aisrm-sidebar', title: 'Serplio', icon: 'chart-area' }, body)
    );
  }
  wp.plugins.registerPlugin('aisrm-sidebar', { render: Sidebar, icon: 'chart-area' });
})(window.wp);
