<?php
/**
 * The verdict gauge  (owner: M4)
 *
 * Expects $score (int 0..100) and $band (from band_ui()) in scope.
 *
 * A 270-degree dial drawn in plain SVG. Every arc is the same path with
 * pathLength="100", so a length along the arc IS a score: the value arc is
 * $score units long, and the band zones on the inner ring start and stop at
 * the real cut-offs in engine/evaluate.php (15, 30, 60).
 *
 * Without JavaScript the gauge is drawn at its final value. main.js only
 * rewinds it and plays the fill, so nothing depends on the script.
 */

$cx = 120;
$cy = 120;

/** Point on a circle at a given score (0 = bottom left, 100 = bottom right). */
$point = static function (float $value, float $radius) use ($cx, $cy): array {
    $angle = deg2rad(135 + 270 * $value / 100);
    return [round($cx + $radius * cos($angle), 2), round($cy + $radius * sin($angle), 2)];
};

/** The 270-degree arc at a given radius, as an SVG path. */
$arc = static function (float $radius) use ($point): string {
    [$x1, $y1] = $point(0, $radius);
    [$x2, $y2] = $point(100, $radius);
    return "M $x1 $y1 A $radius $radius 0 1 1 $x2 $y2";
};

// The band zones, from engine/evaluate.php's score_band().
$zones = [
    ['safe', 0, 15],
    ['unclear', 15, 30],
    ['suspicious', 30, 60],
    ['dangerous', 60, 100],
];
?>
<figure class="gauge gauge--<?= e($band['slug']) ?>" data-score="<?= $score ?>">
  <svg class="gauge__svg" viewBox="0 0 240 222" role="img"
       aria-label="Risk score <?= $score ?> out of 100, <?= e($band['label']) ?>">
    <defs>
      <linearGradient id="gauge-fill" gradientUnits="userSpaceOnUse" x1="30" y1="0" x2="210" y2="0">
        <stop offset="0" class="gauge__stop-start"/>
        <stop offset="1" class="gauge__stop-end"/>
      </linearGradient>
    </defs>

    <?php for ($v = 0; $v <= 100; $v += 5):
        $major = in_array($v, [0, 15, 30, 60, 100], true);
        [$x1, $y1] = $point($v, 99);
        [$x2, $y2] = $point($v, $major ? 109 : 104);
    ?>
      <line class="gauge__tick<?= $major ? ' gauge__tick--major' : '' ?>" x1="<?= $x1 ?>" y1="<?= $y1 ?>" x2="<?= $x2 ?>" y2="<?= $y2 ?>"/>
    <?php endfor; ?>

    <?php foreach ([0, 15, 30, 60, 100] as $v): [$x, $y] = $point($v, 119); ?>
      <text class="gauge__scale" x="<?= $x ?>" y="<?= $y ?>" text-anchor="middle" dominant-baseline="middle"><?= $v ?></text>
    <?php endforeach; ?>

    <path class="gauge__track" d="<?= $arc(88) ?>" pathLength="100"/>
    <path class="gauge__value" d="<?= $arc(88) ?>" pathLength="100"
          style="stroke-dashoffset: <?= 100 - $score ?>"/>

    <?php foreach ($zones as [$slug, $from, $to]): ?>
      <path class="gauge__zone gauge__zone--<?= $slug ?>" d="<?= $arc(72) ?>" pathLength="100"
            style="stroke-dasharray: <?= $to - $from - 0.8 ?> 200; stroke-dashoffset: <?= -$from - 0.4 ?>"/>
    <?php endforeach; ?>

    <text class="gauge__score" x="<?= $cx ?>" y="<?= $cy + 6 ?>" text-anchor="middle"><?= $score ?></text>
    <text class="gauge__out-of" x="<?= $cx ?>" y="<?= $cy + 34 ?>" text-anchor="middle">out of 100</text>
  </svg>
</figure>
