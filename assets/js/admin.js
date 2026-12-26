/**
 * WP Domain Mapping Admin Scripts (4.0 kit notices, no native alert/confirm dialogs).
 */
(function ($) {
  'use strict';

  function showInlineNotice($container, message, level) {
    if (!$container || !$container.length) {
      return;
    }
    var norm = level === 'ok' ? 'ok' : (level === 'warn' ? 'warn' : 'bad');
    $container.find('.dm-inline-js-notice').remove();
    if ($container.closest('.wenpai-app').length && window.wenpaiAdmin && typeof window.wenpaiAdmin.notice === 'function') {
      var el = window.wenpaiAdmin.notice({
        level: norm,
        text: message,
        container: $container[0],
        fade: norm === 'ok'
      });
      if (el && el.parentElement) {
        el.parentElement.classList.add('dm-inline-js-notice');
      }
      return;
    }
    var role = norm === 'bad' ? 'alert' : 'status';
    $container.prepend(
      $('<div class="wenpai-notice-wrap dm-inline-js-notice"></div>').append(
        $('<div class="notice ' + norm + '" role="' + role + '"></div>').append($('<span></span>').text(message))
      )
    );
  }

  function removeQueryParam(url, key) {
    try {
      var u = new URL(url, window.location.origin);
      u.searchParams.delete(key);
      return u.toString();
    } catch (e) {
      return url;
    }
  }

  function buildStatusPill(status) {
    var key = String(status || 'info').toLowerCase();
    var map = {
      success: { label: '成功', cls: 'pill ok' },
      warning: { label: '跳过', cls: 'pill warn' },
      error: { label: '失败', cls: 'pill bad' }
    };
    var meta = map[key] || { label: '提示', cls: 'pill' };
    return $('<span></span>').addClass(meta.cls).text(meta.label);
  }

  $(function () {
    var cfg = window.wpDomainMapping || {};
    var ajaxUrl = cfg.ajaxUrl || window.ajaxurl || '';
    var nonces = cfg.nonces || {};
    var nonce = nonces.domainMapping || cfg.nonce || '';
    var msgs = cfg.messages || {};

    // Initialize declarative progress bar widths (zero inline style attrs in PHP).
    $('[data-dm-progress]').each(function () {
      var pct = parseInt($(this).attr('data-dm-progress'), 10);
      if (!isNaN(pct)) {
        $(this).css('width', Math.max(0, Math.min(100, pct)) + '%');
      }
    });

    // Sync site selector dropdown with manual blog_id input.
    $(document).on('change', '.dm-site-select', function () {
      var val = $(this).val();
      if (val) {
        $(this).closest('form').find('.dm-blog-id-input').val(val);
      }
    });

    // One-click copy for DNS CNAME / A record values.
    $(document).on('click', '.dm-copy-btn', function (e) {
      e.preventDefault();
      var $btn = $(this);
      var text = String($btn.data('copy') || '');
      if (!text) {
        return;
      }
      var origLabel = $btn.text();
      var done = function () {
        $btn.text(msgs.copied || '已复制');
        setTimeout(function () {
          $btn.text(origLabel);
        }, 1600);
      };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done, function () {
          showInlineNotice($btn.closest('.card, .wenpai-app'), msgs.copyFailed || '复制失败，请手动复制。', 'bad');
        });
        return;
      }
      var $tmp = $('<textarea class="screen-reader-text"></textarea>').val(text).appendTo('body');
      $tmp[0].select();
      try {
        document.execCommand('copy');
        done();
      } catch (err) {
        showInlineNotice($btn.closest('.card, .wenpai-app'), msgs.copyFailed || '复制失败，请手动复制。', 'bad');
      }
      $tmp.remove();
    });

    // Refresh dashboard widget status via dm_refresh_widget_status AJAX action.
    $(document).on('click', '.dm-refresh-widget-status', function (e) {
      e.preventDefault();
      var $btn = $(this);
      var $box = $btn.closest('.postbox, .inside, .wenpai-app');
      $btn.prop('disabled', true);
      $.post(ajaxUrl, {
        action: 'dm_refresh_widget_status',
        nonce: nonce,
        blog_id: $btn.data('blog-id') || 0
      }).done(function (res) {
        if (res && res.success) {
          showInlineNotice($box, (res.data && res.data.message) || '状态已刷新。', 'ok');
        } else {
          showInlineNotice($box, (res && res.data) || msgs.error || '刷新失败。', 'bad');
        }
      }).fail(function () {
        showInlineNotice($box, msgs.error || '网络请求失败。', 'bad');
      }).always(function () {
        $btn.prop('disabled', false);
      });
    });

    // Single-domain health check handler using dedicated dm_check_domain_health nonce.
    $(document).on('click', '.dm-check-health-btn', function (e) {
      e.preventDefault();
      var $btn = $(this);
      var $box = $btn.closest('.card, .wenpai-app, .inside');
      var domain = $btn.data('domain') || '';
      if (!domain) {
        return;
      }
      var origLabel = $btn.text();
      $btn.prop('disabled', true).text(msgs.checking || '检测中...');
      $.post(ajaxUrl, {
        action: 'dm_check_domain_health',
        domain: domain,
        nonce: nonces.healthCheck || nonce
      }).done(function (res) {
        if (res && res.success) {
          showInlineNotice($box, domain + ' 健康检查已完成，正在刷新状态。', 'ok');
          setTimeout(function () {
            window.location.reload();
          }, 900);
        } else {
          showInlineNotice($box, (res && res.data) || '健康检查失败。', 'bad');
          $btn.prop('disabled', false).text(origLabel);
        }
      }).fail(function () {
        showInlineNotice($box, '健康检查请求失败。', 'bad');
        $btn.prop('disabled', false).text(origLabel);
      });
    });

    // Subsite self-service single-domain DNS & HTTPS verification (in-place DOM update).
    $(document).on('click', '.dm-user-check-dns-btn', function (e) {
      e.preventDefault();
      var $btn = $(this);
      var $row = $btn.closest('tr');
      var $box = $btn.closest('.card, .wenpai-app');
      var domain = String($btn.data('domain') || '');
      if (!domain) {
        return;
      }
      var origLabel = $btn.text();
      $btn.prop('disabled', true).text(msgs.checking || '检测中...');
      $.post(ajaxUrl, {
        action: 'dm_user_check_domain_health',
        domain: domain,
        nonce: nonces.userHealthCheck || nonce
      }).done(function (res) {
        if (res && res.success && res.data) {
          var d = res.data;
          var tone = d.tone === 'ok' ? 'dm-status-ok' : (d.tone === 'warn' ? 'dm-status-warn' : 'dm-status-bad');
          var summaryText = String(d.dns_label || '') + ' · ' + String(d.ssl_label || '');
          var $cell = $row.find('[data-dm-user-health-cell]');
          if ($cell.length) {
            $cell.empty().append($('<span></span>').addClass(tone).text(summaryText));
            if (d.last_check) {
              $cell.append($('<span class="dm-site-meta"></span>').text(String(d.last_check)));
            }
          }
          showInlineNotice($box, String(d.message || msgs.dnsCheckDone || '已完成检测。'), d.tone === 'bad' ? 'warn' : 'ok');
        } else {
          var errText = (res && typeof res.data === 'string') ? res.data : (msgs.dnsCheckFailed || '解析检测失败，请稍后重试。');
          showInlineNotice($box, errText, 'bad');
        }
      }).fail(function () {
        showInlineNotice($box, msgs.dnsCheckFailed || '解析检测失败，请稍后重试。', 'bad');
      }).always(function () {
        $btn.prop('disabled', false).text(origLabel);
      });
    });

    // Live batch health check polling when progress card is active.
    var $progressBox = $('[data-dm-health-running="1"]');
    var pollTimer = null;
    var pollRetries = 0;
    var batchBusy = false;

    function runBatchStep($box, $triggerBtn) {
      if (batchBusy) {
        return;
      }
      batchBusy = true;
      var origText = $triggerBtn && $triggerBtn.length ? $triggerBtn.text() : '';
      if ($triggerBtn && $triggerBtn.length) {
        $triggerBtn.prop('disabled', true).text(msgs.checking || '检测中...');
      }

      $.post(ajaxUrl, {
        action: 'dm_check_domain_health_batch',
        nonce: nonces.healthBatch || nonce
      }).done(function (res) {
        pollRetries = 0;
        if (!res || !res.success) {
          showInlineNotice($box.closest('.card, .wenpai-app'), (res && res.data) || '批量检测出错。', 'bad');
          return;
        }
        var d = res.data || {};
        var pct = typeof d.percentage === 'number' ? d.percentage : (d.complete ? 100 : 0);
        var doneCount = d.processed || 0;
        var totalCount = d.total || 0;
        $box.find('.dm-health-progress-text').text('已检测 ' + doneCount + ' / ' + totalCount + ' 个域名（' + pct + '%）');
        $box.find('.dm-progress-fill').css('width', pct + '%');
        if (d.complete) {
          if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
          }
          setTimeout(function () {
            window.location.href = removeQueryParam(window.location.href, 'checking');
          }, 1000);
        }
      }).fail(function () {
        pollRetries += 1;
        if (pollRetries >= 5 && pollTimer) {
          clearInterval(pollTimer);
          pollTimer = null;
          showInlineNotice($box.closest('.card, .wenpai-app'), '批量检测轮询多次失败，请稍后刷新页面重试。', 'bad');
        }
      }).always(function () {
        batchBusy = false;
        if ($triggerBtn && $triggerBtn.length) {
          $triggerBtn.prop('disabled', false).text(origText);
        }
      });
    }

    if ($progressBox.length) {
      pollTimer = setInterval(function () {
        runBatchStep($progressBox, null);
      }, 3000);
    }

    // Manual next-batch trigger & stop handlers.
    $(document).on('click', '.dm-start-batch-health', function (e) {
      e.preventDefault();
      var $btn = $(this);
      var $box = $progressBox.length ? $progressBox : $btn.closest('.card, .wenpai-app');
      runBatchStep($box, $btn);
    });

    $(document).on('click', '.dm-stop-batch-health', function (e) {
      e.preventDefault();
      var $box = $(this).closest('.card, .wenpai-app');
      if (pollTimer) {
        clearInterval(pollTimer);
        pollTimer = null;
      }
      $.post(ajaxUrl, {
        action: 'dm_stop_health_check',
        nonce: nonces.healthStop || nonce
      }).done(function (res) {
        showInlineNotice($box, (res && res.success) ? '已停止批量健康检查。' : ((res && res.data) || '停止失败。'), (res && res.success) ? 'ok' : 'bad');
        if (res && res.success) {
          setTimeout(function () {
            window.location.href = removeQueryParam(window.location.href, 'checking');
          }, 800);
        }
      });
    });

    // CSV batch import handler with upload progress & XSS-safe result details table.
    $(document).on('submit', '.dm-import-csv-form', function (e) {
      e.preventDefault();
      var $form = $(this);
      var $card = $form.closest('.card, .wenpai-app');
      var $btn = $form.find('.dm-import-submit-btn');
      var $prog = $card.find('.dm-import-progress');
      var $fill = $card.find('.dm-import-progress-fill');
      var $progTxt = $card.find('.dm-import-progress-text');
      var $resBox = $card.find('.dm-import-results');
      var $summary = $resBox.find('.dm-import-summary');
      var $details = $resBox.find('.dm-import-details');

      var formData = new FormData(this);
      formData.append('action', 'dm_import_csv');
      if (!formData.get('domain_mapping_import_nonce') && nonces.importCsv) {
        formData.append('domain_mapping_import_nonce', nonces.importCsv);
      }

      $btn.prop('disabled', true);
      $prog.prop('hidden', false);
      $fill.css('width', '0%');
      $progTxt.text(msgs.importing || '正在上传并导入 CSV...');

      $.ajax({
        url: ajaxUrl,
        type: 'POST',
        data: formData,
        dataType: 'json',
        processData: false,
        contentType: false,
        xhr: function () {
          var xhr = new window.XMLHttpRequest();
          if (xhr.upload) {
            xhr.upload.addEventListener('progress', function (evt) {
              if (evt.lengthComputable) {
                var pct = Math.round((evt.loaded / evt.total) * 100);
                $fill.css('width', pct + '%');
                $progTxt.text((msgs.importing || '正在上传并导入 CSV...') + ' ' + pct + '%');
              }
            }, false);
          }
          return xhr;
        }
      }).done(function (res) {
        $prog.prop('hidden', true);
        $resBox.prop('hidden', false);
        $summary.empty();
        $details.empty();

        if (res && res.success && res.data) {
          showInlineNotice($summary, res.data.message || 'CSV 导入已完成。', 'ok');
          var list = Array.isArray(res.data.details) ? res.data.details : [];
          if (list.length) {
            var $tbl = $('<table class="tbl"><thead><tr><th>状态</th><th>明细</th></tr></thead><tbody></tbody></table>');
            var $tbody = $tbl.find('tbody');
            $.each(list, function (_, item) {
              var st = String((item && item.status) || 'info');
              var msg = String((item && item.message) || '');
              var $tr = $('<tr></tr>');
              $tr.append($('<td></td>').append(buildStatusPill(st)));
              $tr.append($('<td></td>').text(msg));
              $tbody.append($tr);
            });
            $details.append($tbl);
          }
        } else {
          var errMsg = (res && typeof res.data === 'string') ? res.data : (msgs.importError || 'CSV 导入失败。');
          showInlineNotice($summary, errMsg, 'bad');
        }
      }).fail(function () {
        $prog.prop('hidden', true);
        $resBox.prop('hidden', false);
        $summary.empty();
        showInlineNotice($summary, msgs.importError || 'CSV 导入请求失败。', 'bad');
        $details.empty();
      }).always(function () {
        $btn.prop('disabled', false);
      });
    });
  });
})(jQuery);
