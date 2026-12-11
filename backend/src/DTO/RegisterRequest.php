<?php

namespace App\DTO;

use App\Model\AccountLanguage;
use Symfony\Component\Validator\Constraints as Assert;

class RegisterRequest
{
    #[Assert\NotBlank(message: 'Email is required')]
    #[Assert\Email(message: 'Invalid email format')]
    #[Assert\Length(max: 128)]
    public string $email;

    #[Assert\NotBlank(message: 'Password is required')]
    #[Assert\Length(
        min: 8,
        max: 64,
        minMessage: 'Password must be at least 8 characters',
        maxMessage: 'Password cannot be longer than 64 characters'
    )]
    #[Assert\Regex(
        pattern: '/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)/',
        message: 'Password must contain at least one uppercase letter, one lowercase letter, and one number'
    )]
    public string $password;

    /**
     * UI language used on the signup screen. Stored before the verification email.
     */
    #[Assert\Choice(choices: AccountLanguage::SUPPORTED)]
    public ?string $language = null;

    /**
     * Paid plan: a level this install sells, such as EDU, CORE or PRO. Used only when registration mode is admission.
     */
    public ?string $plan = null;

    /**
     * Invitation code. Used only when registration mode is admission.
     */
    public ?string $code = null;
}
