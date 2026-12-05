/* AI SEO Rank Manager – admin UI */
(function ($) {
  'use strict';
  var S = (window.AISRM && AISRM.strings) || {};

  function esc(v) { return $('<div>').text(v == null ? '' : String(v)).html(); }

  function request(action, args, extra) {
    var data = $.extend({ action: 'aisrm_' + action, nonce: AISRM.nonce, args: JSON.stringify(args || {}) }, extra || {});
    return $.post(AISRM.ajax, data);
  }

  function errMsg(xhr) {
    return (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || S.error;
  }

  function toast(msg, type) {
    if (!msg) { return; }
    var $t = $('<div class="aisrm-toast is-' + (type || 'ok') + '" role="status"></div>').text(msg);
    $('body').append($t);
    setTimeout(function () { $t.addClass('is-visible'); }, 10);
    setTimeout(function () { $t.removeClass('is-visible'); setTimeout(function () { $t.remove(); }, 300); }, type === 'error' ? 8000 : 4500);
  }

  function errorBox(msg) {
    return '<div class="aisrm-error-box"><strong>' + esc(S.error) + '</strong><p>' + esc(msg) + '</p></div>';
  }

  /* ---------- Panels ---------- */
  function loadPanel($p) {
    var args = $p.data('args') || {};
    $p.addClass('is-loading');
    return request('panel', { panel: $p.data('panel'), panel_args: args }).done(function (r) {
      $p.html(r && r.success ? r.data.html : errorBox(r && r.data && r.data.message));
      afterRender($p);
    }).fail(function (xhr) {
      $p.html(errorBox(errMsg(xhr)));
    }).always(function () { $p.removeClass('is-loading'); });
  }

  function reloadPanels() { $('.aisrm-panel').each(function () { loadPanel($(this)); }); }

  function afterRender($scope) {
    $scope.find('.aisrm-count').each(updateCounter);
    if ($scope.find('.aisrm-crawl-progress[data-running="1"]').length) { pollCrawl($scope.closest('.aisrm-panel')); }
  }

  /* ---------- Crawl polling ---------- */
  var polling = false;
  function pollCrawl($panel) {
    if (polling) { return; }
    polling = true;
    (function step() {
      request('crawl_step').done(function (r) {
        if (r && r.success && r.data.status === 'running') {
          var total = r.data.done + r.data.queued, pct = total ? Math.round(r.data.done / total * 100) : 0;
          $panel.find('.aisrm-progress span').css('width', pct + '%');
          $panel.find('.aisrm-crawl-progress p').text(r.data.done + ' / ' + total);
          setTimeout(step, 800);
        } else {
          polling = false;
          loadPanel($panel);
        }
      }).fail(function () { polling = false; setTimeout(function () { loadPanel($panel); }, 5000); });
    })();
  }

  /* ---------- Generic responses ---------- */
  function handle(r, $origin, target) {
    var d = (r && r.data) || {};
    if (!r || !r.success) { toast(d.message || S.error, 'error'); return; }
    if (d.reload) { window.location.reload(); return; }
    if (d.html) {
      var $t = $(d.target || target || '');
      if (!$t.length && $origin) { $t = $origin.closest('.aisrm-result-box, .aisrm-card'); }
      if ($origin && $origin.hasClass('aisrm-to-modal')) { modal(d.html); } else { $t.html(d.html); afterRender($t); }
    }
    if (d.alt !== undefined && $origin) {
      $origin.closest('.aisrm-image-item').find('.aisrm-alt-input').val(d.alt).trigger('focus');
    }
    if (d.force && $origin) {
      var $f = $('<button type="button" class="button button-small aisrm-act aisrm-danger"></button>')
        .text('Force').attr('data-action', 'change_op').attr('data-args', JSON.stringify(d.force));
      $origin.after($f);
      toast(d.message, 'error');
      return;
    }
    if (d.message) {
      var $msg = $origin && $origin.closest('.aisrm-image-item').find('.aisrm-img-msg');
      if ($msg && $msg.length) { $msg.text(d.message); } else { toast(d.message); }
    }
    if (d.reload_panels) { reloadPanels(); }
  }

  function modal(html) {
    var $m = $('<div class="aisrm-modal"><div class="aisrm-modal-inner aisrm-wrap"><button type="button" class="aisrm-modal-close" aria-label="Close">×</button><div class="aisrm-modal-body"></div></div></div>');
    $m.find('.aisrm-modal-body').html(html);
    $('body').append($m);
    $m.on('click', function (e) { if (e.target === this || $(e.target).hasClass('aisrm-modal-close')) { $m.remove(); } });
  }

  /* ---------- Buttons ---------- */
  $(document).on('click', '.aisrm-act', function (e) {
    e.preventDefault();
    var $b = $(this), args = $b.data('args') || {}, action = $b.data('action');
    if ($b.data('confirm') && !window.confirm($b.data('confirm'))) { return; }
    if (action === 'alt_save') { args.alt = $b.closest('.aisrm-image-item').find('.aisrm-alt-input').val(); }
    var label = $b.html();
    $b.prop('disabled', true).addClass('is-busy').text(S.working);
    var target = $b.hasClass('aisrm-to-results') ? '#aisrm-results' : '';
    request(action, args).done(function (r) { handle(r, $b, target); })
      .fail(function (xhr) { toast(errMsg(xhr), 'error'); })
      .always(function () { $b.prop('disabled', false).removeClass('is-busy').html(label); });
  });

  /* ---------- Forms ---------- */
  $(document).on('submit', '.aisrm-ajax-form', function (e) {
    e.preventDefault();
    var $f = $(this), fields = {}, $btn = $f.find('button[type!="button"]').last();
    $.each($f.serializeArray(), function (_, f) { fields[f.name] = f.value; });
    var label = $btn.html();
    $btn.prop('disabled', true).text(S.working);
    var target = $f.data('target');
    if (target) { $(target).html('<div class="aisrm-skeleton"><i></i><i></i><i></i></div>'); }
    request($f.data('action'), {}, fields).done(function (r) {
      if (r && r.success && r.data && r.data.message && target && !r.data.html) {
        $(target).html('<div class="aisrm-inline-notice is-success">' + esc(r.data.message) + '</div>');
        if (r.data.reload_panels) { reloadPanels(); }
        return;
      }
      if (r && !r.success && target) { $(target).html(errorBox(r.data && r.data.message)); return; }
      handle(r, $f, target);
      if ($f.data('reload')) { $f[0].reset(); reloadPanels(); }
    }).fail(function (xhr) {
      if (target) { $(target).html(errorBox(errMsg(xhr))); } else { toast(errMsg(xhr), 'error'); }
    }).always(function () { $btn.prop('disabled', false).html(label); });
  });

  /* ---------- Post selectors ---------- */
  function loadSelect($s) {
    var id = $s.val(), $t = $($s.data('target'));
    if (!id) { $t.empty(); return; }
    $t.html('<div class="aisrm-skeleton"><i></i><i></i><i></i></div>');
    request($s.data('action'), { post_id: id }).done(function (r) {
      $t.html(r && r.success ? r.data.html : errorBox(r && r.data && r.data.message));
      afterRender($t);
    }).fail(function (xhr) { $t.html(errorBox(errMsg(xhr))); });
  }
  $(document).on('change', '.aisrm-post-select', function () { loadSelect($(this)); });

  /* ---------- Character counters ---------- */
  function updateCounter() {
    var $i = $(this), len = ($i.val() || '').length, max = $i.attr('name') === 'seo_title' ? 60 : ($i.attr('name') === 'meta_description' ? 155 : 0);
    var $c = $i.closest('.aisrm-result-field').find('.aisrm-counter');
    $c.text(len + (max ? ' / ' + max : '')).toggleClass('is-over', !!max && len > max);
  }
  $(document).on('input', '.aisrm-count', updateCounter);

  /* ---------- Init ---------- */
  $(document).on('click', '.aisrm-print-btn', function () { window.print(); });

  $(function () {
    $('.aisrm-panel').each(function () { loadPanel($(this)); });
    $('.aisrm-post-select').each(function () { if ($(this).val()) { loadSelect($(this)); } });
  });
})(jQuery);
