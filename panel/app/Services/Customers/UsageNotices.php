<?php

namespace App\Services\Customers;

use App\Models\Customer;
use App\Models\UsageNotice;
use App\Models\User;
use App\Services\Settings\Notifications;
use App\Services\Settings\OutgoingMail;
use App\Support\Locales;

/**
 * 当客户的磁盘或月度流量达到套餐的 85%（warn）以及满额（crit）时，
 * 向其发送邮件。每个级别只发送一次，且仅在用量回落到该级别以下之后
 * 再次发送（流量：下个月）。磁盘满额会拒绝新建站点、邮箱和应用（Quotas），
 * 在强制执行磁盘限额的地方（DiskQuotas），还会拒绝文件写入和来信；
 * 站点在流量超限后仍继续运行。
 */
class UsageNotices
{
    public const KINDS = ['disk', 'traffic'];

    public function __construct(private readonly Quotas $quotas, private readonly OutgoingMail $mail, private readonly DiskQuotas $diskQuotas) {}

    /**
     * 发送所有到期的通知。返回发出的邮件数。
     */
    public function check(): int
    {
        $sent = 0;
        $notices = UsageNotice::all()->groupBy(fn (UsageNotice $n) => $n->customer_id.':'.$n->kind);
        foreach (Customer::with('package')->get() as $customer) {
            $report = $this->quotas->report($customer);
            foreach (self::KINDS as $kind) {
                $level = $report[$kind]['level'];
                $had = $notices->get($customer->id.':'.$kind, collect())->pluck('level')->all();
                // 用量回落：警告可以再次发送。
                $drop = match ($level) {
                    'ok' => $had,
                    'warn' => array_intersect($had, ['crit']),
                    default => [],
                };
                if ($drop !== []) {
                    UsageNotice::where('customer_id', $customer->id)->where('kind', $kind)->whereIn('level', $drop)->delete();
                }
                if ($level === 'ok' || in_array($level, $had, true)) {
                    continue;
                }
                $groups = $this->recipientsByLocale($customer);
                $failed = $groups === [];
                foreach ($groups as $locale => $to) {
                    // 以读者的语言发送，数字也一并处理。
                    $failed = Locales::using($locale, fn () => $this->mail->send($to, ...$this->message($customer, $kind, $level, $this->quotas->report($customer)[$kind]))) !== null || $failed;
                }
                if ($failed) {
                    continue; // 下次运行时重试
                }
                UsageNotice::create(['customer_id' => $customer->id, 'kind' => $kind, 'level' => $level, 'sent_at' => now()]);
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * 客户的登录地址，或其联系地址。
     *
     * @return list<string>
     */
    public function recipients(Customer $customer): array
    {
        $emails = User::where('customer_id', $customer->id)->whereNull('removed_at')->whereNull('invite_token')->pluck('email')->all();

        return $emails !== [] ? $emails : array_values(array_filter([$customer->email]));
    }

    /**
     * 按语言划分的收件人：每个登录使用自己的语言，联系地址
     * 使用服务器的默认语言。
     *
     * @return array<string, list<string>>
     */
    public function recipientsByLocale(Customer $customer): array
    {
        $users = User::where('customer_id', $customer->id)->whereNull('removed_at')->whereNull('invite_token')->get();
        if ($users->isEmpty()) {
            return $customer->email ? [Locales::serverDefault() => [$customer->email]] : [];
        }

        return $users->groupBy(fn (User $u) => Locales::forUser($u))->map(fn ($g) => $g->pluck('email')->all())->all();
    }

    /**
     * 警告的标题和正文。
     *
     * @param  array{used: int|null, limit: int|null, text: string}  $row
     * @return array{0: string, 1: string}
     */
    public function message(Customer $customer, string $kind, string $level, array $row): array
    {
        $pct = $row['limit'] ? (int) floor(($row['used'] ?? 0) / $row['limit'] * 100) : 0;
        $url = app(Notifications::class)->panelUrl().route('usage', ['tab' => $kind === 'disk' ? 'disk' : 'traffic'], false);
        $package = $customer->package->name;
        $enforced = $kind === 'disk' && $this->diskQuotas->enforcing();
        [$subject, $lines] = match ([$kind, $level]) {
            ['disk', 'warn'] => [__('Your disk space is almost full (:pct%)', ['pct' => $pct]), [
                __('The disk space of your :package plan is almost full: :text used (:pct%).', ['package' => $package, 'text' => $row['text'], 'pct' => $pct]),
                $enforced
                    ? __('When it is full, nothing can be written to your files (uploads, FTP, your sites), incoming e-mail is held back, and no new site, mailbox or application can be created.')
                    : __('When the space is full, no new site, mailbox or application can be created; existing ones keep working.'),
                __('You can free up space by deleting old backups, logs or unused files.'),
            ]],
            ['disk', 'crit'] => [__('Your disk space is full'), [
                __('The disk space of your :package plan is full (:text).', ['package' => $package, 'text' => $row['text']]),
                $enforced
                    ? __('Nothing can be written to your files (uploads, FTP and writes by your sites are refused) and incoming e-mail is held back; sending servers retry for several days. Your sites stay online.')
                    : __('No new site, mailbox or application can be created; your sites and mail keep working.'),
                __('Free up space, or write to your hosting provider to upgrade your plan.'),
            ]],
            ['traffic', 'warn'] => [__('You are close to your monthly traffic limit (:pct%)', ['pct' => $pct]), [
                __('Your sites\' traffic this month is close to the limit of your :package plan: :text (:pct%).', ['package' => $package, 'text' => $row['text'], 'pct' => $pct]),
                __('Your sites do not go offline even if the limit is exceeded. Traffic resets at the start of each month.'),
            ]],
            default => [__('You went over your monthly traffic limit'), [
                __('Your sites\' traffic this month went over the limit of your :package plan (:text).', ['package' => $package, 'text' => $row['text']]),
                __('Your sites keep running; your hosting provider may ask you to upgrade your plan. Traffic resets at the start of each month.'),
            ]],
        };

        return [$subject, __('Hello :name,', ['name' => $customer->name])."\n\n".implode("\n", $lines)."\n\n".__('Details: :url', ['url' => $url])."\n"];
    }
}
