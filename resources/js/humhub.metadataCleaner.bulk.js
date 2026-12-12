/**
 * "Existing files" tab of the Metadata Cleaner settings: starts, pauses,
 * resumes and stops the cleaning job and shows its progress. The batches
 * run in the HumHub background queue; only when the queue runs jobs inside
 * the web request (config.pageDriven) does the page drive them itself.
 *
 * @license AGPL-3.0-or-later
 */
humhub.module('metadataCleaner.bulk', function (module, require, $) {
    var client = require('client');
    var modal = require('ui.modal');

    var state = null;
    var stalled = false;
    var timer = null;

    var root = function () {
        return $('#metadata-cleaner-bulk');
    };

    var render = function () {
        var cfg = module.config;
        var s = state.status;
        var active = s === 'running' || s === 'paused' || s === 'done';
        $('#metadata-cleaner-bulk-start').prop('disabled', s === 'running' || s === 'paused').toggle(s === 'idle' || s === 'done');
        $('#metadata-cleaner-bulk-pause').toggle(s === 'running');
        $('#metadata-cleaner-bulk-resume').toggle(s === 'paused');
        $('#metadata-cleaner-bulk-stop').toggle(s === 'running' || s === 'paused' || s === 'done');
        $('#metadata-cleaner-bulk-dryrun').prop('disabled', s === 'running' || s === 'paused');
        $('#metadata-cleaner-bulk-progress').toggle(active);

        var label = (cfg.labels[s] || s) + (state.dryRun && s !== 'idle' ? ' ' + cfg.labels.dryRunSuffix : '');
        // The status element is the only live region: write it only when
        // the status changes, so that screen readers do not repeat it on
        // every poll.
        setText($('#metadata-cleaner-bulk-status'), label);
        setText($('#metadata-cleaner-tab-bulk'),
            cfg.tabBulkLabel + ((s === 'running' || s === 'paused') ? ' (' + label + ')' : '')
        );

        var pct = state.total > 0 ? Math.min(100, Math.round(state.processed / state.total * 100)) : 0;
        $('#metadata-cleaner-bulk-bar').css('width', pct + '%');
        $('#metadata-cleaner-bulk-progressbar').attr('aria-valuenow', pct);
        $('#metadata-cleaner-bulk-processed').text(state.processed + ' / ' + state.total);
        $('#metadata-cleaner-bulk-cleaned').text(state.cleaned);
        $('#metadata-cleaner-bulk-unchanged').text(state.unchanged);
        $('#metadata-cleaner-bulk-skipped').text(state.skipped);
        $('#metadata-cleaner-bulk-failed').text(state.failed);
        // The warning text is rendered once by the server: only show or
        // hide it, so that the alert is announced when it appears.
        var $stalled = $('#metadata-cleaner-bulk-stalled');
        var showStalled = stalled && s === 'running';
        if (($stalled.css('display') !== 'none') !== showStalled) {
            $stalled.toggle(showStalled);
        }
    };

    var setText = function ($el, text) {
        if ($el.text() !== text) {
            $el.text(text);
        }
    };

    var update = function (res) {
        state = res.state;
        stalled = !!res.stalled;
        render();
        return state;
    };

    var control = function (op, extra) {
        return client.post(module.config.controlUrl, {data: $.extend({op: op}, extra || {})}).then(update);
    };

    // Page driven: the next batch starts as soon as the previous one ends.
    // Queued: the page only polls the progress.
    var step = function () {
        clearTimeout(timer);
        timer = null;
        // Stop polling when the page was left.
        if (!root().length) {
            return;
        }
        if (state.status !== 'running') {
            render();
            return;
        }
        client.post(module.config.stepUrl, {}).then(function (res) {
            update(res);
            if (state.status === 'running') {
                schedule();
            }
        }).catch(function (e) {
            module.log.error(e, true);
            render();
        });
    };

    var schedule = function () {
        clearTimeout(timer);
        if (module.config.pageDriven) {
            step();
        } else {
            timer = setTimeout(step, module.config.pollInterval);
        }
    };

    var start = function () {
        var dryRun = $('#metadata-cleaner-bulk-dryrun').is(':checked');
        var run = function () {
            control('start', {dryRun: dryRun ? 1 : 0}).then(schedule).catch(function (e) {
                module.log.error(e, true);
            });
        };
        if (dryRun) {
            run();
            return;
        }
        var text = module.config.confirm;
        modal.confirm({
            header: text.header,
            body: text.body,
            confirmText: text.confirm,
            cancelText: text.cancel
        }).then(function (confirmed) {
            if (confirmed) {
                run();
            }
        });
    };

    var init = function () {
        if (!root().length) {
            return;
        }
        clearTimeout(timer);
        timer = null;
        state = module.config.state;
        stalled = !!module.config.stalled;
        $('#metadata-cleaner-bulk-start').on('click', start);
        $('#metadata-cleaner-bulk-pause').on('click', function () {
            control('pause');
        });
        $('#metadata-cleaner-bulk-resume').on('click', function () {
            control('resume').then(schedule);
        });
        $('#metadata-cleaner-bulk-stop').on('click', function () {
            control('stop');
        });

        render();
        if (state.status === 'running') {
            step();
        }
    };

    var unload = function () {
        clearTimeout(timer);
        timer = null;
    };

    module.initOnPjaxLoad = true;

    module.export({
        init: init,
        unload: unload
    });
});
