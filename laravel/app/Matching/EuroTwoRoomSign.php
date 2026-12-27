<?php

namespace App\Matching;

/**
 * How a listing's text gives away a euro two-room flat.
 */
enum EuroTwoRoomSign
{
    /** The text says so: "євродвушка", "2к евро" */
    case Named;
    /** The text describes the layout, a kitchen-living room and a bedroom. It may be wrong */
    case Layout;
}
