<?php

namespace App\Services\Mail;

/**
 * "Your AngelNest password was changed": sent after a Forgot password? link
 * sets a new one, so somebody who did not ask finds out and calls the office.
 * Holds no link that changes anything — only the way to sign in.
 */
class PasswordChangedEmail
{
    public const SUBJECT = 'Your AngelNest password was changed';

    public const CATEGORY = 'password-changed';

    public const PLACEHOLDERS = ['first_name', 'center_name', 'changed_at', 'signin_url'];

    /**
     * @param  array<string, string>  $values
     * @return array{subject: string, category: string, html: string, text: string, inline: array}
     */
    public static function render(array $values): array
    {
        return ['subject' => self::SUBJECT, 'category' => self::CATEGORY]
            + MailTemplate::fill('password-changed-email', self::PLACEHOLDERS, $values);
    }
}
