<?php

use App\Services\Places\Shape;

it('finds the corners where streets meet', function () {
    $north = new Shape([[[46.49, 30.70], [46.49, 30.74]]]);
    $south = new Shape([[[46.47, 30.70], [46.47, 30.74]]]);
    $west = new Shape([[[46.46, 30.71], [46.50, 30.71]]]);
    $east = new Shape([[[46.46, 30.73], [46.50, 30.73]]]);

    // named not in the order they go
    $block = Shape::between([$north, $south, $west, $east]);

    expect($block->lines[0])->toHaveCount(5)
        ->and(Shape::point(46.48, 30.72)->isInside($block))->toBeTrue()
        ->and(Shape::point(46.495, 30.72)->isInside($block))->toBeFalse()
        ->and((new Shape([[[46.48, 30.72], [46.48, 30.75]]]))->isInside($block))->toBeNull();
});

it('takes the open side of a block to the ends of its streets', function () {
    // like Канатна and Рішельєвська with Пантелеймонівська across them; both go to the north, one also a little to the south
    $across = new Shape([[[46.47, 30.70], [46.47, 30.74]]]);
    $west = new Shape([[[46.47, 30.71], [46.49, 30.71]]]);
    $east = new Shape([[[46.465, 30.73], [46.49, 30.73]]]);

    $block = Shape::between([$west, $across, $east]);

    expect(Shape::point(46.485, 30.72)->isInside($block))->toBeTrue()
        ->and(Shape::point(46.467, 30.72)->isInside($block))->toBeFalse();
});

it('does not close a block when some streets do not meet', function (Shape ...$streets) {
    expect(Shape::between($streets))->toBeNull();
})->with([
    'two' => [new Shape([[[46.49, 30.70], [46.49, 30.74]]]), new Shape([[[46.46, 30.71], [46.50, 30.71]]])],
    'one is far away' => [
        new Shape([[[46.49, 30.70], [46.49, 30.74]]]), new Shape([[[46.46, 30.71], [46.50, 30.71]]]), new Shape([[[46.10, 30.70], [46.10, 30.74]]]),
    ],
]);

it('sees the middle of a straight street', function () {
    // points only at the ends, 4 km from each other
    $street = new Shape([[[46.46, 30.72], [46.50, 30.72]]]);

    expect($street->isWithin(300, Shape::point(46.48, 30.72)))->toBeNull()
        ->and($street->distanceTo(Shape::point(46.48, 30.72)))->toBeLessThan(50);
});
