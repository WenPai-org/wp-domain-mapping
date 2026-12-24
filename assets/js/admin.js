/**
 * WP Domain Mapping Admin Scripts (no native alert/confirm dialogs).
 */
(function ($) {
  'use strict';

  function showInlineNotice($container, message, level) {
    if (!$container || !$container.length) {
      return;
    }
    var cls = level === 'ok' ? 'notice notice-success' : 'notice notice-error';
    $container.find('.dm-inline-js-notice').remove();
    $container.prepend('<div class="dm-inline-js-notice ' + cls + '"><p>' + $('<div/>').text(message).html() + '</p></div>');
  }

  $(function () {
    var cfg = window.wpDomainMapping || {};
    var ajaxUrl = cfg.ajaxUrl || window.ajaxurl || '';
    var nonce = cfg.nonce || '';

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
          showInlineNotice($box, (res && res.data) || (cfg.messages && cfg.messages.error) || '刷新失败。', 'bad');
        }
      }).fail(function () {
        showInlineNotice($box, (cfg.messages && cfg.messages.error) || '网络请求失败。', 'bad');
      }).always(function () {
        $btn.prop('disabled', false);
      });
    });

    // Quick health check handler without native browser dialogs.
    $(document).on('click', '.dm-check-health-btn', function (e) {
      e.preventDefault();
      var $btn = $(this);
      var $box = $btn.closest('.card, .wenpai-app, .inside');
      var domain = $btn.data('domain') || '';
      if (!domain) {
        return;
      }
      $btn.prop('disabled', true);
      $.post(ajaxUrl, {
        action: 'dm_check_domain_health',
        domain: domain,
        nonce: nonce
      }).done(function (res) {
        if (res && res.success) {
          showInlineNotice($box, domain + ' 健康检查已完成。', 'ok');
        } else {
          showInlineNotice($box, (res && res.data) || '健康检查失败。', 'bad');
        }
      }).fail(function () {
        showInlineNotice($box, '健康检查请求失败。', 'bad');
      }).always(function () {
        $btn.prop('disabled', false);
      });
    });

    // Batch health check / stop handlers referenced cleanly for progressive UI.
    $(document).on('click', '.dm-start-batch-health', function (e) {
      e.preventDefault();
      var $box = $(this).closest('.card, .wenpai-app');
      $.post(ajaxUrl, { action: 'dm_check_domain_health_batch', nonce: nonce }).done(function (res) {
        showInlineNotice($box, (res && res.success) ? '批量健康检查已启动。' : ((res && res.data) || '启动失败。'), (res && res.success) ? 'ok' : 'bad');
      });
    });

    $(document).on('click', '.dm-stop-batch-health', function (e) {
      e.preventDefault();
      var $box = $(this).closest('.card, .wenpai-app');
      $.post(ajaxUrl, { action: 'dm_stop_health_check', nonce: nonce }).done(function (res) {
        showInlineNotice($box, (res && res.success) ? '已停止批量健康检查。' : ((res && res.data) || '停止失败。'), (res && res.success) ? 'ok' : 'bad');
      });
    });

    $(document).on('submit', '.dm-import-csv-form', function (e) {
      e.preventDefault();
      var $form = $(this);
      var $box = $form.closest('.card, .wenpai-app');
      var formData = new FormData(this);
      formData.append('action', 'dm_import_csv');
      formData.append('nonce', nonce);
      $.ajax({
        url: ajaxUrl,
        type: 'POST',
        data: formData,
        processData: false,
        contentType: false
      }).done(function (res) {
        showInlineNotice($box, (res && res.success) ? 'CSV 导入已完成。' : ((res && res.data) || '导入失败。'), (res && res.success) ? 'ok' : 'bad');
      });
    });
  });
})(jQuery);
