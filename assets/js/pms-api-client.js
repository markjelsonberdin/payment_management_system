/**
 * Phase 1 (P1-06): Shared SMS2 Payment Management Frontend API Client (`window.pmsApi`)
 *
 * Centralizes all browser-to-backend JSON fetch calls across SMS2 Payment modules:
 * - Automatic CSRF token resolution (`<meta name="csrf-token">` or hidden input) sent in `X-CSRF-Token`.
 * - Automatic RFC 4122 UUID v4 `X-Correlation-Id` header on every request for end-to-end tracing.
 * - Consistent `401` (session expired), `403` (permission/CSRF denied), and `429` (rate limited)
 *   error handling routed through `window.smsPopup.notify()` (zero inline top banners,
 *   zero native browser dialogs, zero raw HTML injection).
 */
(function (global) {
    'use strict';

    function generateUuidV4() {
        if (global.crypto && typeof global.crypto.randomUUID === 'function') {
            return global.crypto.randomUUID();
        }
        var bytes = new Uint8Array(16);
        if (global.crypto && typeof global.crypto.getRandomValues === 'function') {
            global.crypto.getRandomValues(bytes);
        } else {
            for (var i = 0; i < 16; i++) {
                bytes[i] = Math.floor(Math.random() * 256);
            }
        }
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        var hex = Array.from(bytes, function (b) {
            return (b < 16 ? '0' : '') + b.toString(16);
        }).join('');
        return [
            hex.slice(0, 8),
            hex.slice(8, 12),
            hex.slice(12, 16),
            hex.slice(16, 20),
            hex.slice(20, 32)
        ].join('-');
    }

    function getCsrfToken() {
        if (typeof document === 'undefined') {
            return '';
        }
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && meta.getAttribute('content')) {
            return String(meta.getAttribute('content')).trim();
        }
        var input = document.querySelector('input[name="csrf_token"]');
        if (input && input.value) {
            return String(input.value).trim();
        }
        return '';
    }

    function notifyUser(tone, title, message) {
        if (global.smsPopup && typeof global.smsPopup.notify === 'function') {
            global.smsPopup.notify({
                tone: tone || 'danger',
                title: title || 'Request Error',
                message: message || 'Unable to complete the request.'
            });
        }
    }

    function defaultStatusMessage(status) {
        if (status === 401) {
            return 'Your session has expired. Please sign in again to continue.';
        }
        if (status === 403) {
            return 'You do not have permission for this action, or your security token expired. Please refresh and try again.';
        }
        if (status === 429) {
            return 'Too many requests were sent in a short time. Please wait a moment and try again.';
        }
        return 'The request could not be completed. Please try again.';
    }

    function PmsApiError(message, status, code, correlationId, payload) {
        this.name = 'PmsApiError';
        this.message = message;
        this.status = status;
        this.code = code || 'REQUEST_FAILED';
        this.correlationId = correlationId || '';
        this.payload = payload || null;
    }
    PmsApiError.prototype = Object.create(Error.prototype);
    PmsApiError.prototype.constructor = PmsApiError;

    async function request(url, options) {
        var opts = options || {};
        var method = String(opts.method || 'GET').toUpperCase();
        var correlationId = opts.correlationId || generateUuidV4();
        var silent = Boolean(opts.silent);
        var headers = Object.assign({
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-Correlation-Id': correlationId
        }, opts.headers || {});

        var isWriteMethod = method !== 'GET' && method !== 'HEAD' && method !== 'OPTIONS';
        var csrfToken = opts.csrfToken !== undefined ? String(opts.csrfToken) : getCsrfToken();
        if (isWriteMethod && csrfToken) {
            headers['X-CSRF-Token'] = csrfToken;
        }

        var fetchOpts = {
            method: method,
            credentials: 'same-origin',
            headers: headers
        };

        if (opts.signal) {
            fetchOpts.signal = opts.signal;
        }

        if (opts.body !== undefined && opts.body !== null) {
            if (typeof FormData !== 'undefined' && opts.body instanceof FormData) {
                if (isWriteMethod && csrfToken && !opts.body.has('csrf_token')) {
                    opts.body.append('csrf_token', csrfToken);
                }
                fetchOpts.body = opts.body;
            } else if (typeof opts.body === 'string') {
                if (!headers['Content-Type']) {
                    headers['Content-Type'] = 'application/json; charset=utf-8';
                }
                fetchOpts.body = opts.body;
            } else {
                headers['Content-Type'] = 'application/json; charset=utf-8';
                var payloadObj = Object.assign({}, opts.body);
                if (isWriteMethod && csrfToken && payloadObj.csrf_token === undefined) {
                    payloadObj.csrf_token = csrfToken;
                }
                fetchOpts.body = JSON.stringify(payloadObj);
            }
        }

        var response;
        try {
            response = await fetch(url, fetchOpts);
        } catch (networkErr) {
            if (networkErr && networkErr.name === 'AbortError') {
                throw networkErr;
            }
            var netMsg = 'Unable to reach the server. Check your connection and try again.';
            if (!silent) {
                notifyUser('danger', 'Connection Error', netMsg);
            }
            throw new PmsApiError(netMsg, 0, 'NETWORK_ERROR', correlationId, null);
        }

        var echoedCid = response.headers.get('X-Correlation-Id') || correlationId;
        var data = null;
        var contentType = response.headers.get('Content-Type') || '';
        if (contentType.indexOf('application/json') !== -1) {
            try {
                data = await response.json();
            } catch (parseErr) {
                data = null;
            }
        }

        var logicalFailure = !response.ok || (data && (data.ok === false || data.success === false));
        if (logicalFailure) {
            var errCode = (data && (data.error_code || data.error)) ? String(data.error_code || data.error) : ('HTTP_' + response.status);
            var errMsg = (data && typeof data.message === 'string' && data.message.trim() !== '')
                ? data.message.trim()
                : defaultStatusMessage(response.status);

            if (!silent) {
                var title = response.status === 401
                    ? 'Session Expired'
                    : (response.status === 403
                        ? 'Access Denied'
                        : (response.status === 429 ? 'Rate Limit Reached' : 'Request Failed'));
                var tone = response.status === 429 ? 'warning' : 'danger';
                notifyUser(tone, title, errMsg);
            }
            throw new PmsApiError(errMsg, response.status, errCode, echoedCid, data);
        }

        return {
            ok: true,
            status: response.status,
            correlationId: echoedCid,
            data: data
        };
    }

    global.pmsApi = {
        PmsApiError: PmsApiError,
        generateUuidV4: generateUuidV4,
        getCsrfToken: getCsrfToken,
        request: request,
        get: function (url, options) {
            return request(url, Object.assign({}, options || {}, { method: 'GET' }));
        },
        post: function (url, body, options) {
            return request(url, Object.assign({}, options || {}, { method: 'POST', body: body }));
        },
        put: function (url, body, options) {
            return request(url, Object.assign({}, options || {}, { method: 'PUT', body: body }));
        },
        patch: function (url, body, options) {
            return request(url, Object.assign({}, options || {}, { method: 'PATCH', body: body }));
        },
        del: function (url, body, options) {
            return request(url, Object.assign({}, options || {}, { method: 'DELETE', body: body }));
        }
    };
})(window);
