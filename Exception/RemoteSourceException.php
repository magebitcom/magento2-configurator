<?php
/**
 * Copyright (c) 2026 Magebit, Ltd.
 *
 * Licensed under the MIT License; see the LICENSE file in the project root.
 */

declare(strict_types=1);

namespace Magebit\Configurator\Exception;

/**
 * A remote source was refused or could not be fetched (not https, certificate,
 * redirect, HTTP error). Unlike a missing local file, --ignore-missing-files
 * never skips it.
 */
class RemoteSourceException extends ComponentException
{
}
