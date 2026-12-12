/**
 * ULTAPULTA - Application JavaScript
 * jQuery 3.x + Bootstrap 4 progressive enhancement.
 *
 * Every form works without JavaScript; this file only improves the experience
 * (upload progress, batching, inline validation, confirmations).
 */
$(document).ready(function () {
    'use strict';

    // --------------------------------------------------------
    // Utilities
    // --------------------------------------------------------
    function formatSize(bytes) {
        var units = ['B', 'KB', 'MB', 'GB'];
        var i = 0;
        while (bytes >= 1024 && i < units.length - 1) {
            bytes /= 1024;
            i++;
        }
        return (i === 0 ? bytes : bytes.toFixed(1)) + ' ' + units[i];
    }

    function escapeHtml(text) {
        return $('<div>').text(text === undefined || text === null ? '' : String(text)).html();
    }

    /** Extension rules mirror the server: dotfiles (".gitignore") have none. */
    function fileExtension(name) {
        var base = String(name).split('/').pop();
        if (base.charAt(0) === '.' && base.indexOf('.', 1) === -1) {
            return '';
        }
        var dot = base.lastIndexOf('.');
        return dot > 0 ? base.slice(dot + 1).toLowerCase() : '';
    }

    function extensionsEquivalent(a, b) {
        var aliases = { jpeg: 'jpg', yaml: 'yml', htm: 'html', tiff: 'tif', markdown: 'md' };
        a = aliases[a] || a;
        b = aliases[b] || b;
        return a === b;
    }

    // --------------------------------------------------------
    // Confirmation dialogs for destructive actions
    // --------------------------------------------------------
    $(document).on('click', '[data-confirm]', function (e) {
        var message = $(this).data('confirm') || 'Are you sure?';
        if (!window.confirm(message)) {
            e.preventDefault();
            e.stopImmediatePropagation();
            return false;
        }
    });

    // --------------------------------------------------------
    // Flash messages: success/info fade out; errors and warnings stay
    // until the user closes them, so they can actually be read.
    // --------------------------------------------------------
    window.setTimeout(function () {
        $('.alert-success:not(.alert-permanent), .alert-info:not(.alert-permanent)')
            .filter(function () { return $(this).closest('.modal').length === 0; })
            .fadeTo(500, 0).slideUp(500, function () { $(this).remove(); });
    }, 6000);

    // --------------------------------------------------------
    // Focus the first field when a modal opens (autofocus does not
    // work inside Bootstrap modals)
    // --------------------------------------------------------
    $(document).on('shown.bs.modal', '.modal', function () {
        $(this).find('.js-autofocus').first().trigger('focus').select();
    });

    // --------------------------------------------------------
    // File / folder rename modal trigger
    // --------------------------------------------------------
    $('.btn-rename').on('click', function () {
        $('#renameForm').attr('action', $(this).data('action'));
        $('#rename_new_name').val($(this).data('name'));
        $('#renameModal').modal('show');
    });

    // --------------------------------------------------------
    // Collaborator role change: reveal an explicit Save button instead of
    // submitting on change (keyboard users change selects with arrow keys)
    // --------------------------------------------------------
    $('select.role-select').each(function () {
        var $select = $(this);
        var $save = $select.closest('form').find('.js-role-save');
        var initial = $select.val();
        $save.addClass('d-none');
        $select.on('change', function () {
            $save.toggleClass('d-none', $select.val() === initial);
        });
    });

    // --------------------------------------------------------
    // Copy invitation link helper
    // --------------------------------------------------------
    $('.btn-copy-invite').on('click', function () {
        var $button = $(this);
        var target = $($button.data('target'));
        if (!target.length) {
            return;
        }
        target[0].select();
        var copied = false;
        try {
            copied = document.execCommand('copy');
        } catch (err) {
            copied = false;
        }
        $button.text(copied ? 'Copied!' : 'Press Ctrl+C to copy');
    });

    // --------------------------------------------------------
    // Upload forms (upload dialog and replace dialog)
    // --------------------------------------------------------
    var supportsAjaxUpload = !!(window.FormData && window.XMLHttpRequest && ('upload' in new XMLHttpRequest()));

    $('.js-upload-form').each(function () {
        initUploadForm($(this));
    });

    function initUploadForm($form) {
        var mode = String($form.data('mode') || 'upload');           // 'upload' | 'replace'
        var maxBytes = parseInt($form.data('max-bytes'), 10) || 0;
        var maxFiles = parseInt($form.data('max-files'), 10) || 1;
        var maxRequestBytes = parseInt($form.data('max-request-bytes'), 10) || 0;
        var expectedExt = String($form.data('expected-ext') || '').toLowerCase();

        var $zone = $form.find('.upload-zone');
        var $input = $form.find('.upload-input');
        var $folderInput = $form.find('.upload-folder-input');
        var $list = $form.find('.upload-file-list');
        var $feedback = $form.find('.upload-feedback');
        var $progress = $form.find('.upload-progress');
        var $bar = $progress.find('.progress-bar');
        var $submit = $form.find('.js-upload-submit');
        var $done = $form.find('.js-upload-done');
        var $modal = $form.closest('.modal');

        var selected = [];   // {file, path, error, done}
        var busy = false;
        var changed = false;

        if (!supportsAjaxUpload) {
            // Old browser: leave the plain multipart form exactly as it is
            return;
        }

        if (mode === 'upload' && ('webkitdirectory' in document.createElement('input'))) {
            $form.find('.js-folder-picker').removeClass('d-none');
        }

        function validationError(file) {
            if (file.size === 0) {
                return 'empty files cannot be uploaded';
            }
            if (maxBytes > 0 && file.size > maxBytes) {
                return 'larger than the ' + formatSize(maxBytes) + ' limit';
            }
            if (mode === 'replace' && !extensionsEquivalent(fileExtension(file.name), expectedExt)) {
                return expectedExt ? 'the replacement must be a .' + expectedExt + ' file' : 'the replacement must have no extension';
            }
            return null;
        }

        function addFiles(fileList, useRelativePaths) {
            if (mode === 'replace') {
                selected = [];
            }
            for (var i = 0; i < fileList.length; i++) {
                var file = fileList[i];
                var path = (useRelativePaths && file.webkitRelativePath) ? file.webkitRelativePath : file.name;
                var duplicate = selected.some(function (item) { return item.path === path; });
                if (!duplicate) {
                    selected.push({ file: file, path: path, error: validationError(file), done: false });
                }
                if (mode === 'replace') {
                    break;
                }
            }
            clearFeedback();
            render();
        }

        function render() {
            var html = '';
            var valid = 0;
            var totalBytes = 0;
            selected.forEach(function (item, index) {
                if (!item.error) {
                    valid++;
                    totalBytes += item.file.size;
                }
                html += '<li class="d-flex justify-content-between align-items-center py-1 border-bottom' +
                    (item.error ? ' text-danger' : '') + (item.done ? ' text-muted' : '') + '">' +
                    '<span class="text-truncate mr-2">' + escapeHtml(item.path) +
                    ' <span class="text-muted">(' + formatSize(item.file.size) + ')</span>' +
                    (item.error ? ' - ' + escapeHtml(item.error) : '') +
                    (item.done ? ' - uploaded' : '') + '</span>' +
                    (busy || item.done ? '' : '<button type="button" class="btn btn-link btn-sm p-0 js-remove-file" data-index="' +
                        index + '" aria-label="Remove ' + escapeHtml(item.path) + ' from the upload">remove</button>') +
                    '</li>';
            });
            if (selected.length > 1) {
                html += '<li class="pt-1 text-muted">' + valid + ' of ' + selected.length + ' file(s) ready, ' +
                    formatSize(totalBytes) + ' in total</li>';
            }
            $list.html(html);
            $submit.prop('disabled', busy || valid === 0);
        }

        function clearFeedback() {
            $feedback.empty();
        }

        function showFeedback(type, html) {
            $feedback.html('<div class="alert alert-' + type + ' alert-permanent small mb-0" role="' +
                (type === 'danger' || type === 'warning' ? 'alert' : 'status') + '">' + html + '</div>');
        }

        function setBusy(state) {
            busy = state;
            $input.prop('disabled', state);
            $folderInput.prop('disabled', state);
            $form.find('input[name="note"]').prop('disabled', state);
            $modal.find('[data-dismiss="modal"]').prop('disabled', state);
            $submit.html(state ? '<span class="loading-spinner"></span> Uploading...' : (mode === 'replace' ? 'Upload Replacement' : 'Upload'));
            render();
        }

        function setProgress(fraction) {
            var percent = Math.max(0, Math.min(100, Math.round(fraction * 100)));
            $progress.removeClass('d-none');
            $bar.css('width', percent + '%').attr('aria-valuenow', percent).text(percent + '%');
        }

        function makeBatches(items) {
            var batches = [];
            var current = [];
            var currentBytes = 0;
            var byteBudget = maxRequestBytes > 0 ? Math.floor(maxRequestBytes * 0.9) : 0;
            items.forEach(function (item) {
                var tooMany = current.length >= maxFiles;
                var tooBig = byteBudget > 0 && current.length > 0 && currentBytes + item.file.size > byteBudget;
                if (tooMany || tooBig) {
                    batches.push(current);
                    current = [];
                    currentBytes = 0;
                }
                current.push(item);
                currentBytes += item.file.size;
            });
            if (current.length) {
                batches.push(current);
            }
            return batches;
        }

        function baseFormData() {
            var fd = new FormData();
            $form.find('input[type="hidden"], input[type="text"]').each(function () {
                if (this.name) {
                    fd.append(this.name, this.value);
                }
            });
            return fd;
        }

        function httpErrorMessage(xhr, json) {
            if (json && (json.error || json.message)) {
                return json.error || json.message;
            }
            switch (xhr.status) {
                case 0: return 'Network error. Check your connection and try again; files already uploaded are kept.';
                case 401: return 'Your session has expired. Please sign in again.';
                case 403: return 'You do not have permission to upload here.';
                case 419: return 'Your security token has expired. Refresh the page and try again.';
                case 429: return 'Too many requests. Please wait a few minutes and try again.';
                case 503: return 'The site is under maintenance. Please try again shortly.';
                case 413: return 'The upload is larger than the server allows.';
                default: return 'Upload failed (HTTP ' + xhr.status + '). Please try again.';
            }
        }

        function parseJson(xhr) {
            try {
                return JSON.parse(xhr.responseText);
            } catch (err) {
                return null;
            }
        }

        function upload(batches) {
            var pending = selected.filter(function (item) { return !item.error && !item.done; });
            var totalBytes = pending.reduce(function (sum, item) { return sum + item.file.size; }, 0) || 1;
            var sentBytes = 0;
            var results = [];
            var index = 0;

            setBusy(true);
            setProgress(0);
            showFeedback('info', 'Uploading ' + pending.length + ' file(s)... Please keep this window open.');

            function next() {
                if (index >= batches.length) {
                    finish(results);
                    return;
                }
                var batch = batches[index++];
                var batchBytes = batch.reduce(function (sum, item) { return sum + item.file.size; }, 0);
                var fd = baseFormData();
                batch.forEach(function (item) {
                    if (mode === 'replace') {
                        fd.append('file', item.file, item.file.name);
                    } else {
                        fd.append('files[]', item.file, item.file.name);
                        fd.append('paths[]', item.path);
                    }
                });

                var xhr = new XMLHttpRequest();
                xhr.open('POST', $form.attr('action'));
                xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                xhr.setRequestHeader('Accept', 'application/json');
                xhr.upload.addEventListener('progress', function (evt) {
                    if (evt.lengthComputable) {
                        setProgress((sentBytes + batchBytes * (evt.loaded / evt.total)) / totalBytes);
                    }
                });
                xhr.onload = function () {
                    var json = parseJson(xhr);
                    if (xhr.status === 200 && json && json.results) {
                        sentBytes += batchBytes;
                        setProgress(sentBytes / totalBytes);
                        json.results.forEach(function (result, i) {
                            results.push(result);
                            if (batch[i] && result.status !== 'failed') {
                                batch[i].done = true;
                            }
                        });
                        next();
                        return;
                    }
                    // Edit conflict: the server kept the upload; go to the conflict page
                    if (mode === 'replace' && json && json.conflict && json.redirect) {
                        setProgress(1);
                        window.location.href = json.redirect;
                        return;
                    }
                    if (mode === 'replace' && json && json.ok && json.redirect) {
                        setProgress(1);
                        window.location.href = json.redirect;
                        return;
                    }
                    stop(httpErrorMessage(xhr, json), xhr.status === 401);
                };
                xhr.onerror = function () {
                    stop(httpErrorMessage({ status: 0 }, null), false);
                };
                xhr.send(fd);
            }

            function stop(message, needsLogin) {
                setBusy(false);
                showFeedback('danger', escapeHtml(message) +
                    (needsLogin ? ' <a href="/login">Sign in</a>' : '') +
                    (results.length ? '<br>' + summarize(results) : ''));
                if (results.some(function (r) { return r.status !== 'failed'; })) {
                    changed = true;
                }
            }

            next();
        }

        function summarize(results) {
            var counts = { created: 0, versioned: 0, unchanged: 0, failed: 0 };
            var failures = [];
            results.forEach(function (r) {
                counts[r.status] = (counts[r.status] || 0) + 1;
                if (r.status === 'failed') {
                    failures.push(r);
                }
            });
            var parts = [];
            if (counts.created) { parts.push(counts.created + ' new file' + (counts.created === 1 ? '' : 's')); }
            if (counts.versioned) { parts.push(counts.versioned + ' new version' + (counts.versioned === 1 ? '' : 's')); }
            if (counts.unchanged) { parts.push(counts.unchanged + ' unchanged (identical content)'); }
            var html = parts.length ? escapeHtml(parts.join(', ')) + '.' : '';
            if (failures.length) {
                html += '<div class="mt-1"><strong>' + failures.length + ' not uploaded:</strong><ul class="mb-0 pl-3">';
                failures.forEach(function (f) {
                    html += '<li>' + escapeHtml(f.name) + ' - ' + escapeHtml(f.message) + '</li>';
                });
                html += '</ul></div>';
            }
            return html;
        }

        function finish(results) {
            var failed = results.filter(function (r) { return r.status === 'failed'; }).length;
            changed = changed || results.length > failed;
            setBusy(false);
            setProgress(1);

            if (failed === 0) {
                showFeedback('success', results.length === 1 ? escapeHtml(results[0].message) : summarize(results));
                window.setTimeout(function () { window.location.reload(); }, 1200);
                return;
            }

            showFeedback(failed === results.length ? 'danger' : 'warning', summarize(results));
            $submit.addClass('d-none');
            $done.removeClass('d-none');
        }

        // ---- events ----
        $input.on('change', function () {
            addFiles(this.files, false);
            this.value = '';
        });
        $folderInput.on('change', function () {
            addFiles(this.files, true);
            this.value = '';
        });

        $list.on('click', '.js-remove-file', function () {
            selected.splice(parseInt($(this).data('index'), 10), 1);
            render();
        });

        $zone.on('dragenter dragover', function (e) {
            e.preventDefault();
            e.stopPropagation();
            $zone.addClass('dragover');
        }).on('dragleave drop', function (e) {
            e.preventDefault();
            e.stopPropagation();
            $zone.removeClass('dragover');
        }).on('drop', function (e) {
            var dt = e.originalEvent.dataTransfer;
            if (dt && dt.files && dt.files.length && !busy) {
                addFiles(dt.files, false);
            }
        });

        $form.on('submit', function (e) {
            e.preventDefault();
            if (busy) {
                return; // prevents double submission
            }
            var ready = selected.filter(function (item) { return !item.error && !item.done; });
            if (!ready.length) {
                showFeedback('warning', selected.length
                    ? 'None of the selected files can be uploaded. Remove them or choose others.'
                    : 'Choose at least one file to upload.');
                return;
            }
            upload(mode === 'replace' ? [ready.slice(0, 1)] : makeBatches(ready));
        });

        $done.on('click', function () {
            window.location.reload();
        });

        $modal.on('hide.bs.modal', function (e) {
            if (busy) {
                e.preventDefault(); // do not close mid-upload
            }
        }).on('hidden.bs.modal', function () {
            if (changed) {
                window.location.reload();
            }
        });

        $(window).on('beforeunload', function (e) {
            if (busy) {
                e.preventDefault();
                return 'An upload is still in progress.';
            }
        });

        // Allow the page-level drop target (the file list) to feed this form
        $form.data('addFiles', addFiles);
        render();
    }

    // Dropping files onto the file list opens the upload dialog with them selected
    $('.js-drop-upload[data-upload-modal]').each(function () {
        var $target = $(this);
        var $modal = $($target.data('upload-modal'));
        var $form = $modal.find('.js-upload-form');
        if (!$form.length || !$form.data('addFiles')) {
            return;
        }
        $target.on('dragenter dragover', function (e) {
            e.preventDefault();
            $target.addClass('dragover');
        }).on('dragleave drop', function (e) {
            e.preventDefault();
            $target.removeClass('dragover');
        }).on('drop', function (e) {
            var dt = e.originalEvent.dataTransfer;
            if (dt && dt.files && dt.files.length) {
                $form.data('addFiles')(dt.files, false);
                $modal.modal('show');
            }
        });
    });
});
