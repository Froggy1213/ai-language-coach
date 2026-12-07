<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PasswordChangedNotification extends Notification
{
    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        assert($notifiable instanceof User);

        $forgotPasswordUrl = rtrim((string) config('app.frontend_url'), '/').'/forgot-password';

        return (new MailMessage)
            ->subject('【Kirie】パスワードが変更されました')
            ->greeting("{$notifiable->name}さん、こんにちは。")
            ->line('ご利用中のKirieアカウントのパスワードが変更されました。')
            ->line('ご自身による操作である場合は、このメールを破棄していただいて問題ありません。')
            ->action('パスワードを再設定する', $forgotPasswordUrl)
            ->line('この変更に心当たりがない場合は、第三者による不正アクセスの可能性があります。速やかに上記のボタンからパスワードの再設定を行ってください。');
    }
}
