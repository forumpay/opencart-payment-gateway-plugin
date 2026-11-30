jQuery(document).ready(function($) {
  const SECRET_MASK = '******';
  const INVALID_URL_ERROR_CODE = 4022;
  const testCredentialsUrl = $('#payment_forumpay_api_test').data('test-credentials-url');
  const $apiEnvField = $('#payment_forumpay_api_url');
  const $apiUrlOverrideField = $('#payment_forumpay_api_url_override');
  const $apiUserField = $('#payment_forumpay_api_user');
  const $apiSecretField = $('#payment_forumpay_api_key');
  const $webhookUrlField = $('#payment_forumpay_webhook_url');
  const $credentialNotice = $('#forumpay-api-url-change-notice');
  const $apiTestButton = $('#payment_forumpay_api_test');
  const $apiTestModal = $('#forumpayApiTestModal');
  const $apiTestModalTitle = $('#forumpayApiTestModalLabel');
  const $apiTestModalBody = $('#forumpayApiTestModalBody');

  function normalizeUrl(url) {
    url = (url || '').trim();
    if (!url) {
      return '';
    }

    return url.replace(/\/+$/, '').toLowerCase();
  }

  function escapeHtml(value) {
    return $('<span>').text(value == null ? '' : String(value)).html();
  }

  const savedBaseline = {
    apiEnv: normalizeUrl($apiEnvField.val()),
    override: normalizeUrl($apiUrlOverrideField.val()),
  };

  function apiEnvChanged(env) {
    return normalizeUrl(env) !== savedBaseline.apiEnv;
  }

  function overrideChanged(override) {
    return normalizeUrl(override) !== savedBaseline.override;
  }

  function envOrOverrideChanged() {
    return apiEnvChanged($apiEnvField.val()) || overrideChanged($apiUrlOverrideField.val());
  }

  function secretMissingForEnvChange() {
    const value = ($apiSecretField.val() || '').trim();
    return value === '' || value === SECRET_MASK;
  }

  function needsRealSecretForEnvChange() {
    return envOrOverrideChanged() && secretMissingForEnvChange();
  }

  function updateCredentialNotice() {
    $credentialNotice.toggle(needsRealSecretForEnvChange());
  }

  function updateTestButtonState() {
    $apiTestButton.prop('disabled', needsRealSecretForEnvChange());
    updateCredentialNotice();
  }

  $apiEnvField.on('change', updateTestButtonState);
  $apiUrlOverrideField.on('change input', updateTestButtonState);
  $apiSecretField.on('input change', updateTestButtonState);
  updateTestButtonState();

  const permissionNotices = {
    MISSING_PERMISSIONS:
      'This API key cannot sell. Create an API key with Can perform Payments (can_sell) enabled, then use that key here. Checkout will not work until then.',
    EXCESS_PERMISSIONS:
      'This API key has more permissions than OpenCart needs. Create a new API key with only Can perform Payments (can_sell), then use that key here.',
    UNKNOWN:
      'API key permissions could not be verified.',
  };

  function emphasizeSellPermission(text) {
    const phrase = 'Can perform Payments (can_sell)';
    const escapedPhrase = escapeHtml(phrase);
    const replacement = '<strong class="forumpay-test-emphasis">' +
      escapeHtml('Can perform Payments') + '</strong> (<code>can_sell</code>)';

    return escapeHtml(text).split(escapedPhrase).join(replacement);
  }

  function detailLine(label, value) {
    if (value === undefined || value === null || value === '') {
      return '';
    }

    return '<p class="mb-1"><span class="forumpay-test-label"><strong>' +
      escapeHtml(label) + ':</strong></span> ' + escapeHtml(value) + '</p>';
  }

  function buildAlertHtml(type, title, bodyHtml, spacingClass) {
    return '<div class="alert alert-' + type + ' ' + (spacingClass || 'mb-0') + '" role="alert">' +
      '<p class="forumpay-test-heading mb-2">' + escapeHtml(title) + '</p>' +
      bodyHtml +
      '</div>';
  }

  function buildPermissionsNoticeHtml(permissionsStatus, permissions) {
    const notice = permissionNotices[permissionsStatus];
    if (!notice) {
      return '';
    }

    const chips = Array.isArray(permissions) && permissions.length > 0
      ? permissions.map(function (permission) {
          return '<code class="forumpay-permission-chip">' + escapeHtml(permission) + '</code>';
        }).join('')
      : '<em>' + escapeHtml('none') + '</em>';
    const enabledHtml = Array.isArray(permissions)
      ? '<div class="forumpay-permissions-list">' +
        '<div class="forumpay-test-label"><strong>' + escapeHtml('Enabled permissions:') + '</strong></div>' +
        '<div class="forumpay-permission-chips">' + chips + '</div>' +
        '</div>'
      : '';

    let type = 'warning';
    if (permissionsStatus === 'MISSING_PERMISSIONS') {
      type = 'danger';
    } else if (permissionsStatus === 'UNKNOWN') {
      type = 'info';
    }

    return '<div class="alert alert-' + type + ' mt-3 mb-0" role="alert">' +
      '<p class="forumpay-test-heading mb-2">' + escapeHtml('API Key Permissions') + '</p>' +
      '<p class="mb-2">' + emphasizeSellPermission(notice) + '</p>' +
      enabledHtml +
      '</div>';
  }

  function buildConnectionHtml(response) {
    const message = response && response.message;
    const permissionsStatus = response && response.permissionsStatus;
    const credentialsOk = message === 'OK';
    const missingPermissions = permissionsStatus === 'MISSING_PERMISSIONS';
    const isSuccess = credentialsOk && !missingPermissions;
    const alertType = missingPermissions
      ? 'danger'
      : (isSuccess ? 'success' : 'warning');
    const heading = missingPermissions
      ? 'API Test Failed'
      : (isSuccess ? 'API Test Successful' : 'API Test Results');
    const status = missingPermissions
      ? 'This API key cannot sell'
      : (isSuccess
        ? 'Connected to ForumPay successfully'
        : 'Connection issues detected');

    return buildAlertHtml(
      alertType,
      heading,
      detailLine('Server Response', message) + detailLine('API Status', status)
    );
  }

  // Delivery status values come from the ForumPay webhook notification (last_status).
  function webhookFailureReason(status, responseCode) {
    switch (status) {
      case 'ok':
        // Delivered with a 2xx response, but the body was not this shop's webhook reply
        return 'Wrong response body';
      case 'wrong_response_code':
        return responseCode ? 'Wrong response code (HTTP ' + responseCode + ')' : 'Wrong response code';
      case 'timeout':
        return 'Timeout';
      case 'connection_error':
        return 'Connection error';
      case 'system_error':
        return 'System error';
      default:
        return 'Unknown error';
    }
  }

  function buildWebhookHtml(response) {
    const webhookSuccess = response && response.webhookSuccess;
    const webhook = response && response.webhookPingResponse;
    if (!webhookSuccess || !webhook) {
      return '';
    }

    const isSuccess = webhookSuccess === 'OK';
    let bodyHtml = detailLine('Webhook responded', webhookSuccess);

    if (!isSuccess) {
      bodyHtml += detailLine('Reason', webhookFailureReason(webhook.status, webhook.responseCode));
      if (webhook.duration !== undefined && webhook.duration !== null) {
        bodyHtml += detailLine('Duration', webhook.duration + ' seconds');
      }
      bodyHtml += detailLine('Webhook URL', webhook.webhookUrl);

      if (webhook.responseCode) {
        bodyHtml += detailLine('Response Code', webhook.responseCode);
      }

      if (webhook.responseBody) {
        bodyHtml += detailLine('Response Body', webhook.responseBody);
      }
    }

    return buildAlertHtml(
      isSuccess ? 'success' : 'danger',
      isSuccess ? 'Webhook Test Successful' : 'Webhook Test Failed',
      bodyHtml,
      'mt-3 mb-0'
    );
  }

  function showTestResult(title, contentHtml) {
    $apiTestModalTitle.text(title);
    $apiTestModalBody.html(contentHtml);

    if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
      bootstrap.Modal.getOrCreateInstance($apiTestModal.get(0)).show();
      return;
    }

    $apiTestModal.addClass('show').css('display', 'block');
  }

  function formatErrorHtml(error) {
    let message = '';

    if (error?.responseJSON?.code > 0 && error.responseJSON.code !== INVALID_URL_ERROR_CODE) {
      message += error.responseJSON.code + ' - ';
    }

    message += error?.responseJSON?.message ?? 'Unknown error occurred. Please contact support.';

    return buildAlertHtml('danger', 'API Test Failed', '<p class="mb-0">' + escapeHtml(message) + '</p>');
  }

  $apiTestButton.on('click', function(e) {
    e.preventDefault();

    if (needsRealSecretForEnvChange()) {
      updateCredentialNotice();
      $apiSecretField.focus();
      return;
    }

    var $button = $(this);
    var originalText = $button.text();
    $button.prop('disabled', true);
    $button.text('Testing ...');

    $.ajax({
      url: testCredentialsUrl,
      type: 'POST',
      contentType: 'application/json',
      dataType: 'json',
      data: JSON.stringify({
        apiEnv: $apiEnvField.val(),
        apiKey: $apiUserField.val(),
        apiSecret: ($apiSecretField.val() || '').trim(),
        apiUrlOverride: $apiUrlOverrideField.val(),
        webhookUrl: ($webhookUrlField.val() || '').trim(),
      }),
      showLoader: true,
      success: function(response) {
        updateTestButtonState();
        $button.text(originalText);
        showTestResult(
          'API Test Results',
          buildConnectionHtml(response) +
            buildPermissionsNoticeHtml(
              response && response.permissionsStatus,
              response && response.permissions
            ) +
            buildWebhookHtml(response)
        );
      },
      error: function(error) {
        updateTestButtonState();
        $button.text(originalText);
        showTestResult('API Test Error', formatErrorHtml(error));
      }
    });
  });

  const fields = [
    'accept_underpayment',
    'accept_overpayment',
  ];

  function initializeFieldHandlers(field) {
    $(`input[name="payment_forumpay_${field}"]`).change(() => {
      togglePaymentOptions(field);
    });

    $(`input[name="payment_forumpay_${field}_modify_order_total"]`).change(() => {
      toggleModifyOrderDescription(field);
    });
  }

  function togglePaymentOptions(field) {
    const isChecked = $(`input[name="payment_forumpay_${field}"]:checked`).val() === "1";

    $(`input[name="payment_forumpay_${field}_threshold"]`).closest('.row').toggle(isChecked);
    $(`input[name="payment_forumpay_${field}_modify_order_total"]`).closest('.row').toggle(isChecked);

    validateThreshold(field, isChecked);
    toggleModifyOrderDescription(field);
  }

  function validateThreshold(field, isChecked) {
    const thresholdElement = $(`input[name="payment_forumpay_${field}_threshold"]`);

    if (thresholdElement.length === 0) {
      return;
    }

    const maxValue = 99.99;
    const message = field === 'accept_underpayment'
      ? 'Please enter a valid percentage between 0 and 100 or leave blank to accept any underpayment amount.'
      : 'Please enter a valid percentage between 0 and 100 or leave blank to accept any overpayment amount.';

    if (!isChecked) {
      thresholdElement[0].setCustomValidity('');
      return;
    }

    thresholdElement.off('input').on('input', function () {
      const value = this.value;
      const floatValue = parseFloat(value);
      const isValid = value === '' || (!isNaN(floatValue) && floatValue >= 0.01 && floatValue <= maxValue);
      this.setCustomValidity(isValid ? '' : message);
      this.reportValidity();
    });

    thresholdElement.off('blur').on('blur', function () {
      const value = this.value.trim();

      if (!isNaN(value) && value !== '') {
        const floatValue = Number(value);
        const decimals = (value.split('.')[1] || '').length;

        if (decimals > 2) {
          this.value = floatValue.toFixed(2);
        }
      }

      if (/^0\d+/.test(value) || parseFloat(value) === 0) {
        this.value = 0;
      }

      const normalizedValue = this.value;
      const floatNormalized = parseFloat(normalizedValue);
      const isValid = normalizedValue === '' || (!isNaN(floatNormalized) && floatNormalized >= 0.01 && floatNormalized <= maxValue);
      this.setCustomValidity(isValid ? '' : message);
    });
  }

  function toggleModifyOrderDescription(field) {
    const isModifyOrderChecked = $(`input[name="payment_forumpay_${field}_modify_order_total"]:checked`).val() === "1";
    const isModifyOrderVisible = $(`input[name="payment_forumpay_${field}"]:checked`).val() === "1";

    $(`input[name="payment_forumpay_${field}_modify_order_total_description"]`).closest('.row').toggle(isModifyOrderVisible && isModifyOrderChecked);
    $(`input[name="payment_forumpay_${field}_modify_order_total_description"]`).prop('required', isModifyOrderVisible && isModifyOrderChecked);
  }

  fields.forEach(field => {
    togglePaymentOptions(field);
    initializeFieldHandlers(field);
  });
});
