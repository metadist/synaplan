<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * Keeps a person's reload choice out of the way of every write that does
 * not mean to change it.
 *
 * The choice is the key `reload` in BPAYMENTDETAILS, and it holds the
 * consent to automatic charges. The entity manager writes that column as a
 * whole. A Stripe webhook, a sync with Stripe, or any other code that
 * loaded the account, changed another key and flushed would therefore
 * write the copy of `reload` it loaded, also when the person has switched
 * the automatic reload off in the meantime. That would bring a withdrawn
 * consent back.
 *
 * This listener runs inside the flush, right before the account's UPDATE
 * and in its transaction. When the write leaves `reload` as the account was
 * loaded with it, the write did not mean to change it: the stored value is
 * read with the row locked and goes into the column instead. A write that
 * does change `reload` is left as it is. The choice itself is written with
 * one statement for its key ({@see UserRepository::storePaymentDetail()})
 * and does not pass here.
 *
 * Listening on the entity covers every flush of an account, wherever it
 * happens, without each caller knowing about reloads.
 */
#[AsEntityListener(event: Events::preUpdate, method: 'keepStoredChoice', entity: User::class)]
final readonly class ReloadChoiceGuard
{
    public function __construct(
        private UserRepository $users,
    ) {
    }

    /**
     * Puts the stored reload choice into a whole-column write that did not
     * change it. The entity manager computes the UPDATE again after this
     * call, from the account as it is then.
     */
    public function keepStoredChoice(User $user, PreUpdateEventArgs $event): void
    {
        if (!$event->hasChangedField('paymentDetails')) {
            return;
        }
        $loaded = self::choiceIn($event->getOldValue('paymentDetails'));
        $written = self::choiceIn($event->getNewValue('paymentDetails'));
        if ($loaded !== $written) {
            return;
        }

        $stored = $this->users->lockedPaymentDetail((int) $user->getId(), ReloadSettings::KEY);
        if ($stored === $written) {
            return;
        }
        $details = $user->getPaymentDetails();
        if (null === $stored) {
            unset($details[ReloadSettings::KEY]);
        } else {
            $details[ReloadSettings::KEY] = $stored;
        }
        $user->setPaymentDetails($details);
    }

    /** The reload choice inside one value of the column, or null when it holds none. */
    private static function choiceIn(mixed $paymentDetails): mixed
    {
        return is_array($paymentDetails) ? ($paymentDetails[ReloadSettings::KEY] ?? null) : null;
    }
}
