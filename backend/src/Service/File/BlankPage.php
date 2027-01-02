<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * Tells a page without anything on it from a picture of something.
 *
 * A vision model is asked for the text of a page. When the page is empty it
 * often answers all the same ("The page is entirely blank and white ..."),
 * and that sentence would be kept as the text of the document.
 */
final class BlankPage
{
    /** @param string $png absolute path to the picture of one page */
    public static function is(string $png): bool
    {
        $picture = is_file($png) ? @imagecreatefrompng($png) : false;
        if (false === $picture) {
            return false;
        }

        // Cuts off the margin of one colour. Nothing is left of a page that is all margin.
        return false === @imagecropauto($picture, IMG_CROP_SIDES);
    }
}
