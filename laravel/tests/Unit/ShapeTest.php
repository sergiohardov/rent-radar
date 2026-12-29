<?php

use App\Services\Places\Shape;

it('sees the middle of a straight street', function () {
    // points only at the ends, 4 km from each other
    $street = new Shape([[[46.46, 30.72], [46.50, 30.72]]]);

    expect($street->isWithin(300, Shape::point(46.48, 30.72)))->toBeNull()
        ->and($street->distanceTo(Shape::point(46.48, 30.72)))->toBeLessThan(50);
});
