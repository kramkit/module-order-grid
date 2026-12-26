<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model;

use Magento\Framework\Exception\LocalizedException;

class ReferenceList
{
    /**
     * Parse literal references separated by commas or line breaks.
     *
     * @param string $value
     * @return string[]
     * @throws LocalizedException
     */
    public function parse(string $value): array
    {
        if (strlen($value) > 2048 || !mb_check_encoding($value, 'UTF-8')) {
            throw new LocalizedException(__('Enter a valid UTF-8 list of at most 2048 bytes.'));
        }

        $value = preg_replace('/(?:\r\n|\r|\n)\z/', '', $value);
        $entries = preg_split('/,|\r\n|\r|\n/', $value);
        if (count($entries) > 50) {
            throw new LocalizedException(__('Enter no more than 50 references.'));
        }

        $references = [];
        foreach ($entries as $entry) {
            if (preg_match('/\p{Cc}/u', $entry)) {
                throw new LocalizedException(__('References cannot contain control characters.'));
            }
            $entry = preg_replace('/^\s+|\s+$/u', '', $entry);
            if ($entry === '' || mb_strlen($entry, 'UTF-8') > 255) {
                throw new LocalizedException(__('Enter a nonempty reference of at most 255 characters.'));
            }
            if (!in_array($entry, $references, true)) {
                $references[] = $entry;
            }
        }

        return $references;
    }
}
