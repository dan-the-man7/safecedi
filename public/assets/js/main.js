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


    /* --- Nav: letters thicken from the middle outwards on hover ---------- */

    // Each label becomes one span per letter, numbered by distance from the
    // middle of the word, so the CSS transition can start in the centre and
    // spread out. Screen readers get the plain label from .sr-only.
    var $vfLinks = $('.site-nav > a').not('.nav-cta').add('.site-nav .link-button');
    $vfLinks.each(function () {
        var $el = $(this);
        var label = $.trim($el.text());
        if (label === '') { return; }
        var chars = Array.from ? Array.from(label) : label.split('');
        var mid = (chars.length - 1) / 2;
        var $word = $('<span class="vf" aria-hidden="true"></span>');
        $.each(chars, function (i, ch) {
            var $ch = $('<span class="vf__ch"></span>')
                .text(ch === ' ' ? '\u00a0' : ch)
                .appendTo($word);
            $ch[0].style.setProperty('--d', Math.round(Math.abs(i - mid)));
        });
        $el.empty().append($('<span class="sr-only"></span>').text(label), $word);
    });

    // Hold each word at its bold width so nothing beside it moves. The bold
    // width is measured on a hidden copy, so the visible word never flickers
    // (phones fire resize as the address bar slides, so this runs often).
    function sizeNavWords() {
        $('.vf').not('.is-measuring').each(function () {
            var $copy = $(this).clone().addClass('is-measuring')
                .css({ position: 'absolute', visibility: 'hidden', width: 'auto' })
                .insertAfter(this);
            $(this).css('width', Math.ceil($copy[0].getBoundingClientRect().width) + 'px');
            $copy.remove();
        });
    }
    if ($('.vf').length) {
        var navWidth = window.innerWidth;
        sizeNavWords();
        if (document.fonts && document.fonts.ready) {
            document.fonts.ready.then(sizeNavWords);
        }
        $(window).on('resize', function () {
            if (window.innerWidth !== navWidth) { navWidth = window.innerWidth; sizeNavWords(); }
        });
    }


    /* --- "Was this result right?" without leaving the result page -------- */

    // The form also works without JavaScript (feedback.php redirects home
    // with a message). With it, the answer is sent in the background and the
    // form is replaced by the reply, so the evidence stays on screen.
    $('.js-feedback').on('click', 'button[name="was_wrong"]', function (event) {
        event.preventDefault();
        var $form = $(event.delegateTarget);
        var data = $form.serializeArray();
        data.push({ name: 'was_wrong', value: $(this).val() });
        $form.find('button').prop('disabled', true);
        $.ajax({ url: $form.attr('action'), method: 'POST', data: $.param(data), dataType: 'json' })
            .always(function (reply, status, xhr) {
                var body = reply && reply.message ? reply : (xhr && xhr.responseJSON) || reply.responseJSON || {};
                var text = body.message || 'That did not save. Try again in a minute.';
                $form.empty().append($('<p class="feedback__thanks" role="status"></p>').text(text));
            });
    });


    /* --- Headlines that write themselves in out of a blur ----------------- */

    // Split each .js-blur-in heading into words, keeping any inner spans (the
    // hero's two lines), and number the words so CSS can stagger them. The
    // full sentence goes on aria-label, so a screen reader still hears one
    // heading rather than a string of separate words.
    var splitWords = function (el, labelled) {
        var count = 0;
        var hide = labelled !== false;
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
                            if (hide) { span.setAttribute('aria-hidden', 'true'); }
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
        if (hide) {
            el.setAttribute('aria-label', $.trim($(el).text()).replace(/\s+/g, ' '));
        }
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

    // The intro clip is a WebM with a see-through background, so the
    // headline shows round the hand while it plays. It plays once, then the
    // still (its last frame) takes over. Without the clip, or in a browser
    // that plays WebM but drops the see-through part (Safari), the still
    // itself tips up into place instead.
    var $stage = $('.hero__stage');
    if ($stage.length && !reduceMotion) {
        var video = $stage.find('.hero__video')[0];
        var settled = false;

        var tipUp = function () {
            if (settled) { return; }
            settled = true;
            if (video) { video.hidden = true; }
            $stage.removeClass('is-loading is-playing').addClass('js-hero');
            $stage[0].getBoundingClientRect();
            setTimeout(function () { $stage.addClass('is-in'); }, 30);
        };

        // Draw the first frame small and look at its top-left corner, which
        // is empty background: it must come out see-through.
        var keepsAlpha = function () {
            try {
                var canvas = document.createElement('canvas');
                canvas.width = 8;
                canvas.height = 8;
                var ctx = canvas.getContext('2d');
                ctx.drawImage(video, 0, 0, 8, 8);
                return ctx.getImageData(0, 0, 1, 1).data[3] < 128;
            } catch (err) {
                return false;
            }
        };

        var canWebm = video && video.canPlayType &&
            video.canPlayType('video/webm; codecs="vp9"') !== '';

        if (!canWebm) {
            tipUp();
        } else {
            $stage.addClass('is-loading');
            var slow = setTimeout(tipUp, 2500); // a slow line gets the still

            $(video).one('loadeddata', function () {
                clearTimeout(slow);
                if (settled) { return; }
                if (!keepsAlpha()) { tipUp(); return; }

                settled = true;
                video.hidden = false;
                $stage.removeClass('is-loading').addClass('is-playing');
                $(video).one('ended', function () {
                    $stage.removeClass('is-playing').addClass('is-done');
                });
                var played = video.play();
                if (played && played.catch) {
                    played.catch(function () { settled = false; tipUp(); });
                }
            });
            video.preload = 'auto';
            video.load();
        }
    }


    /* --- Scroll motion (after the Dusk template and the reference page) --- */

    var $win = $(window);
    var viewH = function () { return window.innerHeight || document.documentElement.clientHeight; };
    var onScroll = [];
    var ticking = false;
    var runScroll = function () {
        ticking = false;
        onScroll.forEach(function (fn) { fn(); });
    };
    var queueScroll = function () {
        if (!ticking) {
            ticking = true;
            window.requestAnimationFrame(runScroll);
        }
    };

    if (!reduceMotion && 'IntersectionObserver' in window && window.requestAnimationFrame) {

        // Blocks rise out of a blur as they come into view. Siblings in the
        // same group follow one another.
        var $reveal = $([
            '.scanner', '.statement', '.tricks__foot', '.section-head',
            '.wall-card', '.stat', '.dash-grid > .card', '.wall-count', '.pager'
        ].join(','));
        $reveal.each(function () {
            var index = $(this).parent().children('.wall-card, .stat, .card').index(this);
            this.style.setProperty('--ri', Math.max(0, index) % 6);
        }).addClass('js-reveal');
        document.body.getBoundingClientRect();

        var rise = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    $(entry.target).addClass('is-in');
                    rise.unobserve(entry.target);
                }
            });
        }, { rootMargin: '0px 0px -8% 0px' });
        $reveal.each(function () { rise.observe(this); });

        // Numbers on the dashboard count up when they come into view.
        $('.stat__value').each(function () {
            var el = this;
            var match = /^([\d,]+)(%?)$/.exec($.trim($(el).text()));
            if (!match) { return; }
            var target = parseInt(match[1].replace(/,/g, ''), 10);
            var suffix = match[2];
            var counter = new IntersectionObserver(function (entries) {
                if (!entries[0].isIntersecting) { return; }
                counter.disconnect();
                $({ n: 0 }).animate({ n: target }, {
                    duration: 1400,
                    easing: 'swing',
                    step: function (now) { el.textContent = Math.round(now).toLocaleString('en-GB') + suffix; },
                    complete: function () { el.textContent = target.toLocaleString('en-GB') + suffix; }
                });
            });
            el.textContent = '0' + suffix;
            counter.observe(el);
        });

        // The statement's words light up one by one as it scrolls past.
        $('.js-scroll-words').each(function () {
            var el = this;
            splitWords(el, false);
            var $words = $(el).find('.word');
            var total = $words.length;
            onScroll.push(function () {
                var box = el.getBoundingClientRect();
                var h = viewH();
                // 0 when the top reaches 85% down the screen, 1 when the
                // bottom reaches 45%.
                var start = h * 0.85;
                var end = h * 0.45;
                var progress = (start - box.top) / ((start - end) + box.height);
                progress = Math.min(1, Math.max(0, progress));
                var lit = progress * total;
                $words.each(function (i) {
                    var v = Math.min(1, Math.max(0, lit - i));
                    this.style.setProperty('--lit', v.toFixed(2));
                });
            });
        });

        // The hero headline drifts up and fades as it scrolls away.
        var $hero = $('.hero');
        if ($hero.length) {
            onScroll.push(function () {
                var y = window.pageYOffset || document.documentElement.scrollTop;
                var hs = Math.min(1, Math.max(0, y / ($hero.outerHeight() || 1)));
                $hero[0].style.setProperty('--hs', hs.toFixed(3));
            });
        }
    }

    // "What SafeCedi looks for": the list item nearest the reading line is
    // lit and the phone beside it shows that trick's example text. This
    // runs with reduced motion too, because the picture is content; the
    // CSS just swaps it without the fade. On narrow screens the phone is
    // pinned at the top, so the reading line sits lower, under the phone.
    $('.js-tricks').each(function () {
        var $section = $(this).closest('.tricks');
        var $items = $(this).children('li');
        var $shots = $section.find('.tricks__shot');
        var current = null;
        $section.addClass('js-tricks-on');
        onScroll.push(function () {
            var line = viewH() * (window.matchMedia('(max-width: 47.99rem)').matches ? 0.74 : 0.5);
            var best = null;
            var bestGap = Infinity;
            $items.each(function () {
                var box = this.getBoundingClientRect();
                var gap = Math.abs(box.top + box.height / 2 - line);
                if (gap < bestGap) { bestGap = gap; best = this; }
            });
            if (best === current) { return; }
            current = best;
            $items.not(best).removeClass('is-active');
            $(best).addClass('is-active');
            // The shot on show now stays underneath (is-prev) while the new
            // one fades in over it, so the picture never dips to black.
            var $next = $shots.filter('[data-shot="' + $(best).data('shot') + '"]');
            var $now = $shots.filter('.is-active').not($next);
            $shots.not($now).removeClass('is-prev');
            $now.removeClass('is-active').addClass('is-prev');
            $next.removeClass('is-prev is-active');
            void $next[0].offsetWidth;   // restart the fade-in
            $next.addClass('is-active');
        });
    });

    if (onScroll.length) {
        $win.on('scroll resize', queueScroll);
        runScroll();
    }

    // Glass cards: a soft glare follows the pointer across the pane.
    if (!reduceMotion) {
        $(document).on('pointermove', '.card, .wall-card, .stat', function (event) {
            var box = this.getBoundingClientRect();
            this.style.setProperty('--gx', (event.clientX - box.left) + 'px');
            this.style.setProperty('--gy', (event.clientY - box.top) + 'px');
        });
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
