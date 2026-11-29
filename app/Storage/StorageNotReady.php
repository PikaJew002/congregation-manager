<?php

namespace App\Storage;

use RuntimeException;

/** The congregation has not finished setting up its recordings storage. */
class StorageNotReady extends RuntimeException {}
