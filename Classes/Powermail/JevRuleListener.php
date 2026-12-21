<?php

declare(strict_types=1);

namespace Webconsulting\WebconJev\Powermail;

use In2code\PowermailCond\Domain\Model\Condition;
use TYPO3\CMS\Extbase\Event\Persistence\AfterObjectThawedEvent;
use TYPO3\CMS\Extbase\Persistence\ObjectStorage;

final class JevRuleListener
{
    public function __invoke(AfterObjectThawedEvent $event): void
    {
        $condition = $event->getObject();
        if (!$condition instanceof Condition) {
            return;
        }

        // Adapt only Jev operators, in place in the evaluation order. The original
        // rule records remain in Extbase's identity map and are never written back.
        /** @var ObjectStorage<\In2code\PowermailCond\Domain\Model\Rule> $rules */
        $rules = new ObjectStorage();
        $changed = false;
        foreach ($condition->getRules() as $rule) {
            if (!$rule instanceof JevRule && JevOperator::tryFrom($rule->getOps()) !== null) {
                $rule = new JevRule($rule);
                $changed = true;
            }
            $rules->attach($rule);
        }
        if ($changed) {
            $rules->_memorizeCleanState();
            $condition->setRules($rules);
        }
    }
}
