define(
    [
        'jquery',
        'block_configurable_reports/jquery.tablesorter',
        'block_configurable_reports/jquery.dataTables',
        'block_configurable_reports/codemirror',
        'block_configurable_reports/sql',
        'core/config',
        'core/notification'
    ], function($, tablesorter, dataTable, CodeMirror, sql, Config, Notification) {

        // The editor wrapping the remote query textarea, when syntax highlighting is on. Setting the
        // textarea's own value is not enough once CodeMirror has taken it over.
        var remoteeditor = null;

        // Whether the print link handler is already listening.
        var printregistered = false;

        /**
         * Ask one of the plugin's AJAX scripts for a category listing or a report.
         *
         * @param {String} script The script to call, relative to the plugin.
         * @param {Object} params The parameters it takes, beyond the course and the sesskey.
         * @return {Promise} Resolved with the decoded response.
         */
        var request = function(script, params) {
            params.courseid = Config.courseId;
            params.sesskey = Config.sesskey;

            var url = Config.wwwroot + '/blocks/configurable_reports/' + script + '?' +
                new URLSearchParams(params).toString();

            return fetch(url, {credentials: 'same-origin'}).then(function(response) {
                if (!response.ok) {
                    throw new Error(response.statusText);
                }
                return response.json();
            }).then(function(data) {
                // An AJAX script answers with the usual 200 and reports the failure in the body.
                if (data && data.error) {
                    throw new Error(data.error);
                }
                return data;
            });
        };

        /**
         * Build an option element. The value and the text come from the repository, so neither is
         * parsed as HTML.
         *
         * @param {String} value
         * @param {String} text
         * @return {HTMLElement}
         */
        var option = function(value, text) {
            var element = document.createElement('option');
            element.value = value;
            element.textContent = text;
            return element;
        };

        /**
         * The values of a list the plugin's AJAX scripts answer with. PHP encodes an array with gaps in its keys
         * as an object.
         *
         * @param {Array|Object} list
         * @return {Array}
         */
        var values = function(list) {
            return Array.isArray(list) ? list : Object.values(list || {});
        };

        /**
         * Go to a URL with one more parameter.
         *
         * @param {String} url
         * @param {String} name
         * @param {String} value
         */
        var gotoWithParam = function(url, name, value) {
            var target = new URL(url, window.location.href);
            target.searchParams.set(name, value);
            window.location.href = target.toString();
        };

        return {
            js_order: function(params) {
                $(params.selector).tablesorter();
                $(params.selector + ' th.header').css({
                    'background-image': 'url(' + params.background + ')',
                    'background-position': 'right center',
                    'background-repeat': 'no-repeat',
                    'cursor': 'pointer'
                });

                $(params.selector + ' th.headerSortUp').css({
                    'background-image': 'url(' + params.backgroundasc + ')'
                });

                $(params.selector + ' th.headerSortDown').css({
                    'background-image': 'url(' + params.backgrounddesc + ')'
                });
            },
            add_jsdatatables: function(params) {
                $(params.selector).dataTable({
                    'bAutoWidth': false,
                    'sPaginationType': 'full_numbers',
                    // The report has its own pagination setting, and the page only holds the rows it asks for, so all of
                    // them are shown at first. Viewers can still pick a page size.
                    'iDisplayLength': -1,
                    'aLengthMenu': [[10, 25, 50, 100, -1], [10, 25, 50, 100, M.str.moodle.all]],
                    'fixedHeader': true,
                    'aaSorting': [],
                    'oLanguage': {
                        'oAria': {
                            'sSortAscending': M.str.block_configurable_reports.datatables_sortascending,
                            'sSortDescending': M.str.block_configurable_reports.datatables_sortdescending,
                        },
                        'oPaginate': {
                            'sFirst': M.str.block_configurable_reports.datatables_first,
                            'sLast': M.str.block_configurable_reports.datatables_last,
                            'sNext': M.str.block_configurable_reports.datatables_next,
                            'sPrevious': M.str.block_configurable_reports.datatables_previous
                        },
                        'sEmptyTable': M.str.block_configurable_reports.datatables_emptytable,
                        'sInfo': M.str.block_configurable_reports.datatables_info,
                        'sInfoEmpty': M.str.block_configurable_reports.datatables_infoempty,
                        'sInfoFiltered': M.str.block_configurable_reports.datatables_infofiltered,
                        'sInfoThousands': M.str.langconfig.thousandssep,
                        'sLengthMenu': M.str.block_configurable_reports.datatables_lengthmenu,
                        'sLoadingRecords': M.str.block_configurable_reports.datatables_loadingrecords,
                        'sProcessing': M.str.block_configurable_reports.datatables_processing,
                        'sSearch': M.str.block_configurable_reports.datatables_search,
                        'sZeroRecords': M.str.block_configurable_reports.datatables_zerorecords
                    }
                });
            },
            cmirror: function() {
                // Documentation can be found @ http://codemirror.net/
                var query = document.getElementById('id_querysql');
                if (query) {
                    var editor = CodeMirror.fromTextArea(query, {
                        mode: "text/x-mysql",
                        rtlMoveVisually: true,
                        indentWithTabs: true,
                        smartIndent: true,
                        lineNumbers: true,
                        autofocus: true,
                    });
                    // CodeMirror only copies the query back to the textarea once the form submits, which is after
                    // the form's own required check has read the textarea, so keep it up to date as it is typed.
                    editor.on('change', function() {
                        editor.save();
                    });
                }

                // Only on the page when a remote report repository is configured.
                var remotequery = document.getElementById('id_remotequerysql');
                if (remotequery) {
                    remoteeditor = CodeMirror.fromTextArea(remotequery, {
                        mode: "text/x-mysql",
                        rtlMoveVisually: true,
                        indentWithTabs: true,
                        smartIndent: true,
                        lineNumbers: true,
                        //    autofocus: true
                    });
                }
            },
            remote_reports: function() {
                var categories = document.getElementById('id_reportcategories');
                var reports = document.getElementById('id_reportsincategory');
                var query = document.getElementById('id_remotequerysql');

                // All three are added together, and only when a repository is configured.
                if (!categories || !reports || !query) {
                    return;
                }

                categories.addEventListener('change', function() {
                    // Keep the placeholder the form rendered, drop the previous category's reports.
                    while (reports.options.length > 1) {
                        reports.remove(1);
                    }
                    reports.selectedIndex = 0;

                    // The placeholder itself names no category to list.
                    if (categories.selectedIndex <= 0) {
                        return;
                    }

                    request('list_reports_in_category.php', {category: categories.value})
                        .then(function(list) {
                            list.forEach(function(report) {
                                reports.appendChild(option(report.fullname, report.name));
                            });
                            return;
                        })
                        .catch(Notification.exception);
                });

                reports.addEventListener('change', function() {
                    // The placeholder, and a list cleared from under a selection, name no report.
                    if (reports.selectedIndex <= 0) {
                        return;
                    }

                    request('get_remote_report.php', {reportname: reports.value})
                        .then(function(response) {
                            query.value = response;
                            if (remoteeditor) {
                                remoteeditor.setValue(response);
                            }
                            return;
                        })
                        .catch(Notification.exception);
                });
            },
            repository_import: function() {
                var categories = document.getElementById('id_crreportcategories');
                var reports = document.getElementById('id_crreportnames');

                // Only on the page when a report repository is configured.
                if (!categories || !reports) {
                    return;
                }

                request('repository.php', {action: 'listreports'})
                    .then(function(list) {
                        values(list).forEach(function(category) {
                            categories.appendChild(option(category.path, category.name));
                        });
                        return;
                    })
                    .catch(Notification.exception);

                categories.addEventListener('change', function() {
                    while (reports.options.length) {
                        reports.remove(0);
                    }
                    reports.appendChild(option('', '...'));

                    // The placeholder itself names no category to list.
                    if (!categories.value) {
                        return;
                    }

                    request('repository.php', {action: 'listcategory', category: categories.value})
                        .then(function(list) {
                            values(list).forEach(function(report) {
                                reports.appendChild(option(report.git_url, report.name));
                            });
                            return;
                        })
                        .catch(Notification.exception);
                });

                reports.addEventListener('change', function() {
                    // The "..." option is not a report.
                    if (!reports.value) {
                        return;
                    }
                    var url = new URL(window.location.href);
                    url.searchParams.set('importurl', reports.value);
                    url.searchParams.set('sesskey', Config.sesskey);
                    window.location.href = url.toString();
                });
            },
            select_redirect: function(params) {
                // Go to the URL with the chosen value, as the add plugin menu and the report column picker do.
                var select = document.getElementById(params.selectid);
                if (!select) {
                    return;
                }
                select.addEventListener('change', function() {
                    if (select.value !== '' && select.value !== '0') {
                        gotoWithParam(params.url, params.param, select.value);
                    }
                });
            },
            print_report: function() {
                if (printregistered) {
                    return;
                }
                printregistered = true;
                document.addEventListener('click', function(e) {
                    var button = e.target.closest('[data-action="block_configurable_reports-print"]');
                    if (!button) {
                        return;
                    }
                    e.preventDefault();

                    var report = document.getElementById(button.dataset.target);
                    var printwindow = window.open('', 'Print');
                    if (!report || !printwindow) {
                        return;
                    }
                    printwindow.document.open();
                    printwindow.document.write('<html><body>' + report.innerHTML + '</body></html>');
                    printwindow.document.close();

                    setTimeout(function() {
                        printwindow.print();
                        printwindow.close();
                    }, 1000);
                });
            }
        };
    });