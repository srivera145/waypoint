<?php
/**
 * The vehicle icons: one top-down drawing per vehicle type, front facing up (north), on a
 * 48 x 48 box centred on the vehicle, so rotating the icon by the heading points it the way
 * it is going. Used by the driving view's puck, the 3D view (public_html/js/vehicle-icon.js
 * turns a symbol into a standalone image) and the vehicle list. Include once per page.
 *
 * Colors come from CSS custom properties on the <svg> that uses a symbol, so one drawing
 * serves every paint color (keel.css .vehicle-icon[data-color]):
 *   --vi-body   the paint
 *   --vi-edge   the outline round the body: white, or dark round a white vehicle, so it reads
 *               on light, dark and satellite maps alike
 * Each drawing has a soft offset shadow under it for the same reason.
 *
 * Keep the drawings in step with Keel\App\Models\VehicleIcon::symbol().
 */

$styles = [
    'shadow' => 'fill:#000;fill-opacity:.3',
    'body' => 'fill:var(--vi-body,#0f8fae);stroke:var(--vi-edge,#fff);stroke-width:1.5;stroke-linejoin:round;paint-order:stroke',
    'glass' => 'fill:#1c2833;fill-opacity:.88',
    'dark' => 'fill:#000;fill-opacity:.2',
    'light' => 'fill:#fff;fill-opacity:.24',
    'lamp' => 'fill:#fff7cc',
    'tail' => 'fill:#e0362c',
    'tire' => 'fill:#22272e;stroke:var(--vi-edge,#fff);stroke-width:1.2;paint-order:stroke',
    'rider' => 'fill:#2d333b;stroke:var(--vi-edge,#fff);stroke-width:1;paint-order:stroke',
    'helmet' => 'fill:#15191e',
];

// Mirrors and lamps come in left/right pairs; these helpers keep both sides identical.
$mirrors = static fn (float $x, float $y, float $out = 2.8): string => sprintf('M%1$.1F %2$.1Fl-%3$.1F -1.1v2.5l%3$.1F 0.5zM%4$.1F %2$.1Fl%3$.1F -1.1v2.5l-%3$.1F 0.5z', -$x, $y, $out, $x);
$lamps = static fn (float $x, float $y): string => sprintf('M%1$.1F %2$.1Fl2.8 -1.2v2l-2.6 0.8zM%3$.1F %2$.1Fl-2.8 -1.2v2l2.6 0.8z', -$x, $y, $x);
$tails = static fn (float $x, float $y, float $w = 2.4): string => sprintf('M%1$.1F %2$.1Fh%3$.1Fv1.4h-%3$.1FzM%4$.1F %2$.1Fh-%3$.1Fv1.4h%3$.1Fz', -$x, $y, $w, $x);
$ribs = static fn (float $x, array $ys): string => implode('', array_map(static fn (float $y): string => sprintf('M%1$.1F %2$.1FH%3$.1FV%4$.1FH%1$.1FZ', -$x, $y, $x, $y + 0.6), $ys));

/** Each symbol: [title, silhouette paths (shadowed and outlined), details [style, path] drawn on top]. */
$symbols = [
    'vi-car' => ['Car', [
        ['body', 'M-8.6 -13.5C-8.6 -18.2 -5.6 -19.8 0 -19.8S8.6 -18.2 8.6 -13.5V14.8C8.6 18.4 6 19.8 0 19.8S-8.6 18.4 -8.6 14.8Z'],
        ['body', $mirrors(8.6, -6.2, 2.4)],
    ], [
        ['glass', 'M-7.2 -8.4C-3 -10 3 -10 7.2 -8.4L6.1 -3.2H-6.1Z'],
        ['glass', 'M-6.2 9.6H6.2L7 12.8C3 14 -3 14 -7 12.8Z'],
        ['glass', 'M-7.7 -2.4H-6.7V8.6L-7.7 9.4ZM7.7 -2.4H6.7V8.6L7.7 9.4Z'],
        ['light', 'M-5 -2.2H5V8.6H-5Z'],
        ['lamp', $lamps(7.4, -17.2)],
        ['tail', $tails(7.6, 17.4)],
    ]],
    'vi-suv' => ['SUV', [
        ['body', 'M-9.6 -15.5C-9.6 -19.6 -6.4 -21 0 -21S9.6 -19.6 9.6 -15.5V17.6C9.6 20.2 7.4 21 0 21S-9.6 20.2 -9.6 17.6Z'],
        ['body', $mirrors(9.6, -7.6, 2.6)],
    ], [
        ['glass', 'M-8.2 -10C-3.5 -11.8 3.5 -11.8 8.2 -10L7 -4.4H-7Z'],
        ['glass', 'M-7.2 15.4H7.2L7.8 18C3.6 18.8 -3.6 18.8 -7.8 18Z'],
        ['glass', 'M-8.7 -3.6H-7.7V14.6L-8.7 15ZM8.7 -3.6H7.7V14.6L8.7 15Z'],
        ['light', 'M-4.4 -3.4H4.4V14H-4.4Z'],
        ['dark', 'M-6 -3H-5V13.6H-6ZM5 -3H6V13.6H5Z'],
        ['lamp', $lamps(8.4, -18.6)],
        ['tail', $tails(8.6, 19, 2.6)],
    ]],
    'vi-pickup' => ['Pickup', [
        ['body', 'M-9.4 -17C-9.4 -21 -6.4 -22.2 0 -22.2S9.4 -21 9.4 -17V20.4C9.4 21.8 8.4 22.2 0 22.2S-9.4 21.8 -9.4 20.4Z'],
        ['body', $mirrors(9.4, -9.6, 2.6)],
    ], [
        ['glass', 'M-8 -11.6C-3.4 -13.2 3.4 -13.2 8 -11.6L6.9 -6.6H-6.9Z'],
        ['light', 'M-6.4 -6H6.4V1.6H-6.4Z'],
        ['glass', 'M-6.6 2.2H6.6V3.8H-6.6Z'],
        ['dark', 'M-7.6 5.6H7.6V19.8H-7.6Z'],
        ['dark', 'M-7.6 20.3H7.6V21.1H-7.6Z'],
        ['lamp', $lamps(8.2, -20)],
    ]],
    // A Class C motorhome: the narrower cab and hood in front, the living box over the cab roof
    // (the cab-over bunk, lighter), an air conditioner and vents on the roof.
    'vi-rv' => ['RV', [
        ['body', 'M-8.4 -18.6C-8.4 -22.4 -5.6 -23.6 0 -23.6S8.4 -22.4 8.4 -18.6V-14.6H9C10.4 -14.6 11 -13.8 11 -12.4V21.4C11 22.8 10.2 23.6 8.8 23.6H-8.8C-10.2 23.6 -11 22.8 -11 21.4V-12.4C-11 -13.8 -10.4 -14.6 -9 -14.6H-8.4Z'],
        ['body', $mirrors(8.4, -16.6, 3.2)],
    ], [
        ['glass', 'M-7.2 -17.6C-3 -18.8 3 -18.8 7.2 -17.6L7.6 -14.8H-7.6Z'],
        ['light', 'M-11 -12.4C-11 -13.8 -10.4 -14.6 -9 -14.6H9C10.4 -14.6 11 -13.8 11 -12.4V-9.4H-11Z'],
        ['dark', 'M-3.8 -1.8H3.8V5.6H-3.8Z'],
        ['light', 'M-2.8 -0.8H2.8V4.6H-2.8Z'],
        ['dark', 'M-1.6 -7.2H1.6V-4.4H-1.6ZM-1.6 11H1.6V13.8H-1.6Z'],
        ['light', 'M-11 6.5H-9.6V18H-11ZM9.6 6.5H11V18H9.6Z'],
        ['lamp', $lamps(7.8, -21.4)],
        ['tail', $tails(10.2, 22, 2)],
    ]],
    'vi-truck' => ['Truck', [
        ['body', 'M-9 -19.4C-9 -22.6 -6.2 -23.6 0 -23.6S9 -22.6 9 -19.4V-12.6H-9Z'],
        ['body', 'M-11 -10.4C-11 -11.2 -10.4 -11.8 -9.6 -11.8H9.6C10.4 -11.8 11 -11.2 11 -10.4V22.4C11 23.2 10.4 23.6 9.6 23.6H-9.6C-10.4 23.6 -11 23.2 -11 22.4Z'],
        ['body', $mirrors(9, -17.6, 3)],
    ], [
        ['glass', 'M-7.8 -18.8C-3.4 -20 3.4 -20 7.8 -18.8L7.2 -15H-7.2Z'],
        ['dark', $ribs(10.4, [-4.6, 2.6, 9.8, 17])],
        ['lamp', $lamps(8.6, -21)],
        ['tail', $tails(10.4, 22, 2)],
    ]],
    // A tractor with a long trailer: the trailer is the same color, lighter.
    'vi-truck-trailer' => ['Truck and trailer', [
        ['body', 'M-8.2 -20C-8.2 -23 -5.6 -24 0 -24S8.2 -23 8.2 -20V-11.6C8.2 -11 7.8 -10.6 7.2 -10.6H-7.2C-7.8 -10.6 -8.2 -11 -8.2 -11.6Z'],
        ['body', $mirrors(8.2, -18.6, 3)],
        ['body', 'M-9.6 -11.6C-9.6 -12.2 -9.2 -12.6 -8.6 -12.6H8.6C9.2 -12.6 9.6 -12.2 9.6 -11.6V23C9.6 23.6 9.2 24 8.6 24H-8.6C-9.2 24 -9.6 23.6 -9.6 23Z'],
    ], [
        ['glass', 'M-7 -19.6C-3 -20.8 3 -20.8 7 -19.6L6.4 -16.4H-6.4Z'],
        ['light', 'M-5.6 -15.8H5.6V-13.4H-5.6Z'],
        ['light', 'M-9.6 -11.6C-9.6 -12.2 -9.2 -12.6 -8.6 -12.6H8.6C9.2 -12.6 9.6 -12.2 9.6 -11.6V23C9.6 23.6 9.2 24 8.6 24H-8.6C-9.2 24 -9.6 23.6 -9.6 23Z'],
        ['dark', $ribs(9, [-6, 0, 6, 12, 18])],
        ['lamp', $lamps(7.8, -21.6)],
        ['tail', $tails(9, 22.4, 2)],
    ]],
    'vi-motorcycle' => ['Motorcycle', [
        ['tire', 'M-1.7 -20.6C-1.7 -21.6 1.7 -21.6 1.7 -20.6V-13.4C1.7 -12.4 -1.7 -12.4 -1.7 -13.4Z'],
        ['tire', 'M-2.2 11.2C-2.2 10 2.2 10 2.2 11.2V20.2C2.2 21.4 -2.2 21.4 -2.2 20.2Z'],
        ['body', 'M-2.6 -13.2C-1.8 -14.4 1.8 -14.4 2.6 -13.2L4.2 -6C4.6 -2 4.4 4 3.4 9.6C2.8 12 -2.8 12 -3.4 9.6C-4.4 4 -4.6 -2 -4.2 -6Z'],
        ['body', 'M-7.6 -12.4H7.6V-10.6H-7.6Z'],
        ['rider', 'M-6.2 -1.6C-6.2 -5 6.2 -5 6.2 -1.6C6.2 1.8 -6.2 1.8 -6.2 -1.6Z'],
    ], [
        ['helmet', 'M0 -7.4A3.4 3.4 0 1 1 0 -0.6A3.4 3.4 0 1 1 0 -7.4Z'],
        ['light', 'M-1.2 -6.2A1.2 1.2 0 1 1 -1.2 -3.8A1.2 1.2 0 1 1 -1.2 -6.2Z'],
        ['lamp', 'M-1.2 -15.4H1.2V-14.2H-1.2Z'],
    ]],
    // Bike and walking routes, and anything unknown: the plain navigation arrow.
    'vi-arrow' => ['Your position', [
        ['body', 'M0 -16L11 14L0 8L-11 14Z'],
    ], []],
];
?>
<svg class="vehicle-icon-sprite" width="0" height="0" aria-hidden="true" focusable="false" data-vehicle-icons>
    <?php foreach ($symbols as $id => [$title, $shapes, $details]): ?>
    <symbol id="<?= $id ?>" viewBox="-24 -24 48 48" data-title="<?= htmlspecialchars($title) ?>">
        <g transform="translate(0.5 1.3)" style="<?= $styles['shadow'] ?>"><?php foreach ($shapes as [, $d]): ?><path d="<?= $d ?>"/><?php endforeach; ?></g>
        <?php foreach ($shapes as [$style, $d]): ?><path d="<?= $d ?>" style="<?= $styles[$style] ?>"/><?php endforeach; ?>
        <?php foreach ($details as [$style, $d]): ?><path d="<?= $d ?>" style="<?= $styles[$style] ?>"/><?php endforeach; ?>
    </symbol>
    <?php endforeach; ?>
</svg>
