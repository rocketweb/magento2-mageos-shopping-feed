<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Test\Unit;

use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * Asserts a tool's classification map names every field a result carries.
 *
 * Mago strips an unclassified scalar silently, so a missing rule shows up as the assistant
 * answering as if the data did not exist.
 */
trait ClassificationAssertions
{
    /**
     * @param array $classification
     * @param array $result
     * @return void
     */
    private function assertResultIsClassified(array $classification, array $result): void
    {
        foreach ($classification as $field => $rule) {
            $this->assertContains($rule[0] ?? null, [PiiClass::PUBLIC, PiiClass::TOKENISE, PiiClass::STRIP], $field);
        }
        $this->assertArrayNotHasKey(PiiClass::ANY, $classification, 'Fields are enumerated, no wildcard.');
        $this->assertSame([], array_diff($this->leafFields($result), array_keys($classification)));
    }

    /**
     * Names of the keys holding a scalar or a list of scalars, at any depth
     *
     * @param array $data
     * @return string[]
     */
    private function leafFields(array $data): array
    {
        $fields = [];
        foreach ($data as $key => $value) {
            $isScalarList = is_array($value) && array_is_list($value)
                && array_filter($value, 'is_array') === [];
            if (is_string($key) && $key !== 'error' && (!is_array($value) || $isScalarList)) {
                $fields[] = $key;
            }
            if (is_array($value) && !$isScalarList) {
                $fields = [...$fields, ...$this->leafFields($value)];
            }
        }

        return array_values(array_unique($fields));
    }
}
