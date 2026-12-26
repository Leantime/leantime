leantime.dashboardController = (function () {

    // Variables (underscore for private variables)

    // One palette for every chart, plugins included. Each colour is at least 3:1 against the
    // card it's drawn on (WCAG 1.4.11): light mode uses darker shades on white, dark mode keeps
    // the brighter ones on dark cards. Grey is the empty part of a progress ring, a quiet track.
    // Green, yellow and red sit side by side in Cumulative Flow. They differ in lightness too,
    // so people with red-green colour blindness can tell them apart (checked with a colour
    // blindness simulation, light and dark). Orange is too close to yellow for one chart.
    // The colour mode (light or dark) is in the color-scheme meta tag. leantime.theme is the
    // theme's name ("default", "minimal"), so it never said "dark".
    var colorScheme = leantime.colorScheme || jQuery('meta[name=color-scheme]').attr('content');
    var palettes = {
        light: {
            red: 'rgb(192, 22, 27)',
            orange: 'rgb(204, 102, 0)',
            yellow: 'rgb(166, 124, 0)',
            green: 'rgb(30, 107, 47)',
            blue: 'rgb(37, 128, 200)',
            purple: 'rgb(153, 102, 255)',
            grey: 'rgb(201, 203, 207)'
        },
        dark: {
            red: 'rgb(239, 83, 80)',
            orange: 'rgb(255, 159, 64)',
            yellow: 'rgb(255, 205, 86)',
            green: 'rgb(129, 193, 92)',
            blue: 'rgb(54, 162, 235)',
            purple: 'rgb(153, 102, 255)',
            grey: 'rgb(71, 85, 105)'
        }
    };
    var chartColors = colorScheme === 'dark' ? palettes.dark : palettes.light;

    // Axis labels, legend text and grid lines follow the theme's text colour, and the gaps
    // between ring segments follow the card colour, so charts read in dark mode too. Chart.js
    // defaults to grey text, black grid lines and white ring borders, made for a white page.
    // The chart library loads with `defer`, so this runs again once it's there; charts are
    // drawn in jQuery ready callbacks, which run after DOMContentLoaded listeners.
    var screenCard = '';
    var applyChartDefaults = function () {
        if (typeof Chart === 'undefined' || !Chart.defaults) {
            return;
        }
        var styles = getComputedStyle(document.documentElement);
        var ink = styles.getPropertyValue('--primary-font-color').trim();
        var card = styles.getPropertyValue('--secondary-background').trim();
        if (!ink) {
            return;
        }
        var probe = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
        probe.fillStyle = ink;
        probe.fillRect(0, 0, 1, 1);
        var rgb = probe.getImageData(0, 0, 1, 1).data;
        var withAlpha = function (alpha) {
            return 'rgba(' + rgb[0] + ', ' + rgb[1] + ', ' + rgb[2] + ', ' + alpha + ')';
        };
        Chart.defaults.color = withAlpha(0.78);
        Chart.defaults.borderColor = withAlpha(0.16);
        if (card) {
            Chart.defaults.elements.arc.borderColor = card;
            screenCard = card;
        }
    };
    applyChartDefaults();
    document.addEventListener('DOMContentLoaded', applyChartDefaults);

    // Paper is white, but a canvas keeps the colours it was drawn with, and the print styles
    // only reach the page around it. So in dark mode the charts take the light palette and the
    // light theme's text colour (#333) before printing, and their screen colours after. Chart.js
    // keeps each chart's axis colours once drawn, so those are set on the chart; an axis colour
    // a chart chose itself (not the default) stays as it is.
    var screenInk = {};
    var printInk = { text: 'rgba(51, 51, 51, 0.78)', grid: 'rgba(51, 51, 51, 0.16)', card: '#fff' };
    var swapChartColours = function (from, to, fromInk, toInk) {
        var pairs = Object.keys(from).map(function (key) {
            return [from[key].slice(4, -1), to[key].slice(4, -1)]; // "r, g, b", also inside rgba()
        });
        var swap = function (colour) {
            if (Array.isArray(colour)) {
                return colour.map(swap);
            }
            if (typeof colour !== 'string') {
                return colour;
            }
            if (colour === fromInk.card) {
                return toInk.card;
            }
            for (var i = 0; i < pairs.length; i++) {
                if (colour.indexOf(pairs[i][0]) > -1) {
                    return colour.replace(pairs[i][0], pairs[i][1]);
                }
            }
            return colour;
        };
        var swapInk = function (options, key, kind) {
            if (options && options[key] === fromInk[kind]) {
                options[key] = toInk[kind];
            }
        };
        Object.values(Chart.instances).forEach(function (chart) {
            chart.data.datasets.forEach(function (dataset) {
                dataset.backgroundColor = swap(dataset.backgroundColor);
                dataset.borderColor = swap(dataset.borderColor);
            });
            Object.values(chart.options.scales || {}).forEach(function (scale) {
                swapInk(scale.ticks, 'color', 'text');
                swapInk(scale.title, 'color', 'text');
                swapInk(scale.grid, 'color', 'grid');
                swapInk(scale.grid, 'borderColor', 'grid');
            });
            chart.update('none');
        });
    };
    window.addEventListener('beforeprint', function () {
        if (colorScheme !== 'dark' || typeof Chart === 'undefined') {
            return;
        }
        screenInk = { text: Chart.defaults.color, grid: Chart.defaults.borderColor, card: screenCard };
        Chart.defaults.color = printInk.text;
        Chart.defaults.borderColor = printInk.grid;
        Chart.defaults.elements.arc.borderColor = printInk.card;
        swapChartColours(palettes.dark, palettes.light, screenInk, printInk);
    });
    window.addEventListener('afterprint', function () {
        if (colorScheme !== 'dark' || typeof Chart === 'undefined' || !screenInk.text) {
            return;
        }
        applyChartDefaults();
        swapChartColours(palettes.light, palettes.dark, printInk, screenInk);
    });

    var _burndownConfig = '';

    var _progressChart = '';

    //Functions

    var prepareHiddenDueDate = function () {

        var thisFriday = moment().startOf('week').add(5, 'days');
        jQuery("#dateToFinish").val(thisFriday.format("YYYY-MM-DD"));

    };

    var initProgressChart = function (chartId, complete, incomplete ) {
        var config = {
            type: 'doughnut',

            data: {
                datasets: [{
                    data: [
                        complete,
                        incomplete

                    ],
                    backgroundColor: [
                            leantime.dashboardController.chartColors.green,
                            leantime.dashboardController.chartColors.grey

                        ],
                    label: leantime.i18n.__("label.project_done")
                }],
                labels: [
                            complete + '% Done',
                            incomplete + '% Open'
                        ]
            },
            options: {
                maintainAspectRatio : false,
                responsive: true,
                plugins: {
                    legend: {
                        position: 'bottom',
                    },
                    title: {
                        display: false,
                        text: ''
                    }
                },
                animation: {
                    animateScale: true,
                    animateRotate: true
                }
            }
        };

        var ctx = document.getElementById(chartId).getContext('2d');
        _progressChart = new Chart(ctx, config);
    };

    var initBurndown = function (labels, plannedData, actualData) {

        moment.locale(leantime.i18n.__("language.code"));

        var MONTHS = labels;
        var config = {
            type: 'line',
            data: {
                labels: labels,
                datasets: [
                    {
                        label: leantime.i18n.__("label.ideal"),
                        backgroundColor: leantime.dashboardController.chartColors.blue,
                        borderColor: leantime.dashboardController.chartColors.blue,
                        data: plannedData,
                        fill: false,
                        lineTension: 0,
                },
                    {
                        label: leantime.i18n.__("label.actual"),
                        backgroundColor: leantime.dashboardController.chartColors.red,
                        borderColor: leantime.dashboardController.chartColors.red,
                        data: actualData,
                        fill: false,
                        lineTension: 0,
                }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio : false,


                hover: {
                    mode: 'nearest',
                    intersect: true
                },

                plugins: {
                    legend: {
                        position: 'bottom',
                    },
                    title: {
                        display: false,
                        text: 'Line Chart'
                    },
                    tooltips: {
                        mode: 'index',
                        intersect: false,
                    }
                },
                scales: {
                    x: {
                        display: true,
                        title: {
                            display: true,
                            text: leantime.i18n.__("label.date"),
                        },
                        type: 'time',
                        time: {
                            unit: 'day'
                        }
                    },
                    y: {
                        display: true,
                        title: {
                            display: true,
                            text: leantime.i18n.__("label.num_tickets")
                        },
                        ticks: {
                            beginAtZero:true
                        }
                    }
                }
            }
        };

        var ctx2 = document.getElementById('sprintBurndown').getContext('2d');
        _burndownChart = new Chart(ctx2, config);

        return _burndownChart;

    };

    var initChartButtonClick = function (id, label, plannedData, actualData, chart) {

        jQuery("#" + id).click(
            function (event) {

                chart.data.datasets[0].data = plannedData;
                chart.data.datasets[1].data = actualData;
                chart.options.scales.y.title.text = label;
                //chart.options.scales.yAxes[0].scaleLabel.labelString = label;
                jQuery(".chartButtons").removeClass('active');
                jQuery(this).addClass('active');
                chart.update();

            }
        );

    };

    var initBacklogBurndown = function (labels, actualData) {

        moment.locale(leantime.i18n.__("language.code"));

        var MONTHS = labels;
        // A 2px line in the card's colour between the stacked areas, so each band has a clear
        // edge even where two colours look alike (colour blindness, print, a dim screen).
        var areaGap = getComputedStyle(document.documentElement).getPropertyValue('--secondary-background').trim() || '#fff';
        var config = {
            type: 'line',
            data: {
                labels: labels,
                datasets: [

                    {
                        label: leantime.i18n.__("label.done_todos"),
                        backgroundColor: leantime.dashboardController.chartColors.green,
                        borderColor: areaGap,
                        borderWidth: 2,
                        data: actualData.done.data,
                        fill: true,
                        lineTension: 0,
                        pointRadius:0,
                },
                    {
                        label: leantime.i18n.__("label.progress_todos"),
                        backgroundColor: leantime.dashboardController.chartColors.yellow,
                        borderColor: areaGap,
                        borderWidth: 2,
                        data: actualData.progress.data,
                        fill: true,
                        lineTension: 0,
                        pointRadius:0,

                },
                    {
                        label: leantime.i18n.__("label.new_todos"),
                        backgroundColor: leantime.dashboardController.chartColors.red,
                        borderColor: areaGap,
                        borderWidth: 2,
                        data: actualData.open.data,
                        fill: true,
                        lineTension: 0,
                        pointRadius:0,

                },

                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio : false,
                hover: {
                    mode: 'nearest',
                    intersect: true
                },
                elements: {
                    point: {
                        pointStyle: "line",
                        radius:"0"
                    }
                },
                plugins: {
                    tooltips: {
                        mode: 'index',
                        intersect: false,
                    },
                    legend: {
                        position: 'bottom',
                    },
                    title: {
                        display: false,
                        text: 'Line Chart'
                    },
                },
                scales: {
                    x: {
                        display: true,
                        title: {
                            display: true,
                            text: leantime.i18n.__("label.date"),

                        },
                        type: 'time',
                        time: {
                            unit: 'day'
                        },
                    },
                    y: {
                        display: true,
                        title: {
                            display: true,
                            text: leantime.i18n.__("label.num_tickets")
                        },
                        ticks: {
                            beginAtZero:true
                        },
                        stacked: true
                    }
                }
            }
        };

        var ctx2 = document.getElementById('backlogBurndown').getContext('2d');
        _burndownChart = new Chart(ctx2, config);

        return _burndownChart;

    };

    var initBacklogChartButtonClick = function (id, actualData, label, chart) {

        jQuery("#" + id).click(
            function (event) {

                chart.data.datasets[0].data = actualData.done.data;

                chart.data.datasets[1].data = actualData.progress.data;
                chart.data.datasets[2].data = actualData.open.data;


                chart.options.scales.y.title.text = label;
                jQuery(".backlogChartButtons").removeClass('active');
                jQuery(this).addClass('active');
                chart.update();

            }
        );

    };

    // Make public what you want to have public, everything else is private
    return {
        chartColors: chartColors,
        initBurndown: initBurndown,
        initChartButtonClick: initChartButtonClick,
        initBacklogBurndown:initBacklogBurndown,
        initBacklogChartButtonClick:initBacklogChartButtonClick,
        initProgressChart:initProgressChart,
        prepareHiddenDueDate:prepareHiddenDueDate
    };
})();
