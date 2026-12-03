<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Report;

/**
 * A CSV cell that a spreadsheet can't read as a formula.
 */
class CsvCell
{
    /**
     * The value, with a leading apostrophe if it starts with =, +, -, @, a tab or a carriage return.
     *
     * @param mixed $value The cell.
     * @return mixed
     */
    public function safe($value)
    {
        return is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'" . $value : $value;
    }
}
