<?php

namespace App\Support\Logos;

use RuntimeException;

/** The image cannot be made into a logo. The message is for the person who chose it. */
class UnusableLogo extends RuntimeException
{
    //
}
