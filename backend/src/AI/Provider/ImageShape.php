<?php

declare(strict_types=1);

namespace App\AI\Provider;

use App\Model\ImageFrame;

/**
 * The picture shape a provider is asked for, where the provider takes a
 * fixed list of aspect ratios instead of a pixel size.
 *
 * A shape the caller asked for never reaches the provider as it came: it
 * goes to the nearest ratio of the provider's list.
 */
final class ImageShape
{
    /** `aspect_ratio` of xAI's POST /v1/images/generations, without "auto". */
    public const XAI_RATIOS = ['1:1', '3:4', '4:3', '9:16', '16:9', '2:3', '3:2', '9:19.5', '19.5:9', '9:20', '20:9', '1:2', '2:1', '21:9', '5:2'];

    /** The picture ratios Higgsfield documents for Soul. */
    public const HIGGSFIELD_RATIOS = ['1:1', '3:4', '4:3', '2:3', '3:2', '9:16', '16:9'];

    /**
     * @param array<mixed>           $options   The provider options of the call
     * @param non-empty-list<string> $allowed   The ratios the provider takes
     * @param string|null            $unasked   What to send when the caller asked for no shape
     * @param bool                   $takesAuto Whether the provider takes "auto"; otherwise "auto" sends nothing
     */
    public static function ratio(array $options, array $allowed, ?string $unasked, bool $takesAuto): ?string
    {
        $frame = ImageFrame::fromOptions($options);
        if (null === $frame) {
            return $unasked;
        }
        if ($frame->auto) {
            return $takesAuto ? ImageFrame::AUTO : null;
        }

        return $frame->nearestRatio($allowed);
    }
}
