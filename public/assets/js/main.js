/*
 * SafeCedi page behaviour  (owner: M4, UI)
 *
 * jQuery only. Every page works without this file: it adds motion and a few
 * conveniences on top of HTML that is already complete. That is why each
 * block starts by checking that its elements exist.
 */
$(function () {

    // Visitors who asked their system for less motion get the end state at once.
    var reduceMotion = window.matchMedia &&
        window.matchMedia('(prefers-reduced-motion: reduce)').matches;


    /* --- Headlines that write themselves in out of a blur ----------------- */

    // Split each .js-blur-in heading into words, keeping any inner spans (the
    // hero's two lines), and number the words so CSS can stagger them. The
    // full sentence goes on aria-label, so a screen reader still hears one
    // heading rather than a string of separate words.
    var splitWords = function (el) {
        var count = 0;
        var walk = function (node) {
            $(node).contents().each(function () {
                if (this.nodeType === 3) {
                    var parts = this.nodeValue.split(/(\s+)/);
                    var frag = document.createDocumentFragment();
                    parts.forEach(function (part) {
                        if (part === '') { return; }
                        if (/^\s+$/.test(part)) {
                            frag.appendChild(document.createTextNode(' '));
                        } else {
                            var span = document.createElement('span');
                            span.className = 'word';
                            span.setAttribute('aria-hidden', 'true');
                            span.style.setProperty('--i', count++);
                            span.textContent = part;
                            frag.appendChild(span);
                        }
                    });
                    this.parentNode.replaceChild(frag, this);
                } else if (this.nodeType === 1) {
                    walk(this);
                }
            });
        };
        el.setAttribute('aria-label', $.trim($(el).text()).replace(/\s+/g, ' '));
        walk(el);
    };

    var $blur = $('.js-blur-in');
    if ($blur.length && !reduceMotion && 'IntersectionObserver' in window) {
        $blur.each(function () { splitWords(this); });
        document.body.getBoundingClientRect(); // apply the blurred start state first

        var seen = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    $(entry.target).addClass('is-in');
                    seen.unobserve(entry.target);
                }
            });
        }, { rootMargin: '0px 0px -10% 0px' });
        $blur.each(function () { seen.observe(this); });
    } else {
        $blur.removeClass('js-blur-in');
    }


    /* --- Home: the hand raising the phone --------------------------------- */

    // With the intro clip: play it once, then swap to the still (the clip's
    // last frame with a see-through background, so it can overlap the
    // headline). Without the clip, the still itself tips up into place.
    var $stage = $('.hero__stage');
    if ($stage.length && !reduceMotion) {
        var video = $stage.find('.hero__video')[0];
        var finish = function () { $stage.removeClass('is-playing').addClass('is-done'); };

        if (video && video.play) {
            video.hidden = false;
            $stage.addClass('is-playing');
            $(video).on('ended error', finish);
            var played = video.play();
            if (played && played.catch) { played.catch(finish); }
        } else {
            $stage.addClass('js-hero');
            $stage[0].getBoundingClientRect();
            setTimeout(function () { $stage.addClass('is-in'); }, 30);
        }
    }


    /* --- Home: paste an example scam -------------------------------------- */

    var $example = $('.js-example');
    if ($example.length) {
        $example.prop('hidden', false).on('click', function () {
            $('#message')
                .val('Dear customer, your MoMo wallet will be blocked within 24 hours. ' +
                     'Dial *170# and confirm your PIN to verify your account. ' +
                     'MTN Mobile Money Official Agent.')
                .trigger('focus');
        });
    }


    /* --- Result page: the gauge ------------------------------------------- */

    var $gauge = $('.gauge');
    var $evidence = $('.message--evidence');

    // How long the gauge takes, matching the 21st.dev demo settings
    // (transition length 1200ms after a 200ms delay).
    var GAUGE_DELAY = 200;
    var GAUGE_LENGTH = 1200;

    if ($gauge.length && !reduceMotion) {
        var score = parseInt($gauge.data('score'), 10) || 0;
        var $number = $gauge.find('.gauge__score');

        // Rewind: draw the arc empty and the number at 0, then let it play.
        $gauge.addClass('is-rewound');
        $number.text('0');
        $gauge[0].getBoundingClientRect(); // make the browser apply the empty state first

        setTimeout(function () {
            $gauge.removeClass('is-rewound');

            // Count the number up alongside the arc.
            $({ n: 0 }).animate({ n: score }, {
                duration: GAUGE_LENGTH,
                easing: 'swing',
                step: function (now) { $number.text(Math.round(now)); },
                complete: function () { $number.text(score); }
            });
        }, GAUGE_DELAY);
    }


    /* --- Result page: the evidence panel ---------------------------------- */

    if ($evidence.length) {

        // Lay out the hand-written notes. This has to wait for the Caveat
        // font, because the width of a note depends on it, and runs again
        // when the window is resized.
        var layoutNotes = function () {
            $evidence.find('.ev-note').css('visibility', '');
            $evidence.find('.ev-note__svg').css('left', '');

            // Size each hand-written note to its real text width, so the PHP
            // estimate never clips a long note.
            $evidence.find('.ev-note__svg').each(function () {
                var text = this.querySelector('text');
                if (text && text.getComputedTextLength) {
                    var width = Math.ceil(text.getComputedTextLength()) + 6;
                    if (width > 6) {
                        this.setAttribute('width', width);
                    }
                }
            });

            // A note near the right edge would stick out of the box (on a phone,
            // off the screen). Slide it left until it fits.
            var boxRight = $evidence[0].getBoundingClientRect().right - 8;
            $evidence.find('.ev-note__svg').each(function () {
                var over = this.getBoundingClientRect().right - boxRight;
                if (over > 0) {
                    this.style.left = (-over) + 'px';
                }
            });

            // Two marks close together on one line would write their notes on
            // top of each other. The note of the heavier signal wins and the
            // other is hidden: its explanation is still in the "why" list below.
            var notes = $evidence.find('.ev-note__svg').get().map(function (svg, order) {
                return {
                    svg: svg,
                    order: order,
                    weight: parseInt($(svg).closest('.ev').data('weight'), 10) || 0
                };
            });
            notes.sort(function (a, b) { return (b.weight - a.weight) || (a.order - b.order); });

            var placed = [];
            notes.forEach(function (note) {
                var box = note.svg.getBoundingClientRect();
                var clash = placed.some(function (other) {
                    return box.left < other.right + 8 && box.right + 8 > other.left &&
                           box.top < other.bottom && box.bottom > other.top;
                });
                if (clash) {
                    $(note.svg).closest('.ev-note').css('visibility', 'hidden');
                } else {
                    placed.push(box);
                }
            });
        };

        if (document.fonts && document.fonts.ready) {
            document.fonts.ready.then(layoutNotes);
        } else {
            layoutNotes();
        }

        var resizeTimer;
        $(window).on('resize', function () {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(layoutNotes, 150);
        });

        // Link each mark with its row in the "why" list, both ways.
        var $page = $('.result');
        var link = function (sig, on) {
            $page.find('[data-sig="' + sig + '"]').toggleClass('is-linked', on);
        };
        $page.on('mouseenter focusin', '[data-sig]', function () {
            link($(this).data('sig'), true);
        });
        $page.on('mouseleave focusout', '[data-sig]', function () {
            link($(this).data('sig'), false);
        });

        // Signals fire one at a time, in reading order: the marker sweeps
        // across the phrase, the note is written above it, and its row in
        // the list appears at the same moment.
        if (!reduceMotion) {
            var $rows = $('.why');
            var count = $rows.length;
            var start = GAUGE_DELAY + 500;
            var step = 480;

            $page.addClass('js-animate');

            for (var i = 0; i < count; i++) {
                (function (sig) {
                    setTimeout(function () {
                        $page.find('.ev[data-sig="' + sig + '"]').addClass('is-shown');
                        $rows.filter('[data-sig="' + sig + '"]').addClass('is-shown');
                    }, start + sig * step);
                })(i);
            }
        }
    }


    /* --- Scam wall -------------------------------------------------------- */

    // Changing a filter applies it straight away. The Apply button stays for
    // visitors without JavaScript, and is hidden for everyone else.
    var $filters = $('.wall-filters');
    if ($filters.length) {
        $filters.find('.js-apply').prop('hidden', true);
        $filters.on('change', 'select', function () {
            $filters.trigger('submit');
        });
    }

    // Long messages are cut to six lines; "Show all" opens one card.
    $('.wall-card__text--clamp').each(function () {
        if (this.scrollHeight > this.clientHeight + 2) {
            var $text = $(this);
            $('<button type="button" class="link-button wall-card__more">Show all</button>')
                .insertAfter($text)
                .on('click', function () {
                    var open = $text.toggleClass('wall-card__text--clamp').hasClass('wall-card__text--clamp');
                    $(this).text(open ? 'Show all' : 'Show less');
                });
        }
    });

});
