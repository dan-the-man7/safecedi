<?php
/**
 * One flagged message, as a card on the scam wall and the home page.
 * (owner: M4, UI)
 *
 * Laid out like the 21st.dev "staggered testimonials" card: a quote mark,
 * the words, then who it is from. Here "who" is the verdict, because the
 * wall never shows the sender or the person who pasted it.
 *
 * Expects $row from scam_wall(): raw_text, submitted_at, score, band.
 */
$cardBand = band_ui($row['band']);
?>
<article class="wall-card wall-card--<?= e($cardBand['slug']) ?>">
  <svg class="wall-card__quote" viewBox="0 0 32 24" width="32" height="24" aria-hidden="true" focusable="false">
    <path d="M0 24V14.4C0 6.6 4.3 1.8 11.6 0l1.6 3.3C9 4.7 7.1 7.5 6.9 11.2H13V24H0Zm19 0V14.4C19 6.6 23.3 1.8 30.6 0l1.4 3.3c-4.2 1.4-6 4.2-6.2 7.9H32V24H19Z"/>
  </svg>
  <p class="wall-card__text wall-card__text--clamp"><?= e(mask_contact_details($row['raw_text'])) ?></p>
  <footer class="wall-card__by">
    <span class="wall-card__avatar" aria-hidden="true">
      <svg viewBox="0 0 40 40" width="40" height="40" focusable="false">
        <circle cx="20" cy="15" r="7"/><path d="M5.5 36c2-8 8-12.5 14.5-12.5S32.5 28 34.5 36"/>
      </svg>
    </span>
    <span class="wall-card__who">
      <span class="wall-card__name">Flagged <?= e(strtolower($cardBand['label'])) ?></span>
      <span class="wall-card__role">
        Score <?= (int) round((float) $row['score']) ?>,
        <time datetime="<?= e(date('c', strtotime($row['submitted_at']))) ?>"><?= e(time_ago($row['submitted_at'])) ?></time>
      </span>
    </span>
  </footer>
</article>
