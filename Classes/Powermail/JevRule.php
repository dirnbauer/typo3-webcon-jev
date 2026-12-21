<?php

declare(strict_types=1);

namespace Webconsulting\WebconJev\Powermail;

use In2code\Powermail\Domain\Model\Form;
use In2code\PowermailCond\Domain\Model\Rule;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Read-only adapter for the condition engine. Keep services out of Extbase's entity graph.
 */
final class JevRule extends Rule
{
    public function __construct(Rule $source)
    {
        $this->uid = $source->getUid();
        $this->title = $source->getTitle();
        $this->startField = $source->getStartField();
        $this->ops = $source->getOps();
        $this->condString = $source->getCondString();
        $this->equalField = $source->getEqualField();
    }

    public function applies(Form $form): bool
    {
        $start = $this->getStartField()?->getUid();
        if ($start === null) {
            return false;
        }
        foreach ($form->getPages() as $page) {
            foreach ($page->getFields() as $field) {
                if ($field->getUid() === $start) {
                    return GeneralUtility::makeInstance(JevRuleEvaluator::class)->evaluate($this, $form);
                }
            }
        }

        return false;
    }
}
