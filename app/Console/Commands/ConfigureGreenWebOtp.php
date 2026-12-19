<?php

namespace App\Console\Commands;

use App\Models\SmsSetting;
use App\Services\GreenWebSmsService;
use Illuminate\Console\Command;

class ConfigureGreenWebOtp extends Command
{
    protected $signature = 'sms:configure-otp
                            {--token= : GreenWeb API token to save (encrypted)}
                            {--enable-otp : Enable OTP verification during registration}';

    protected $description = 'Configure GreenWeb SMS API token, enable SMS gateway and registration OTP verification.';

    public function handle(): int
    {
        $setting = SmsSetting::current();
        $setting->provider = 'greenweb';

        $token = trim((string) $this->option('token'));
        if ($token !== '') {
            $setting->api_token = $token;
        }

        $setting->sms_enabled = true;
        if ($this->option('enable-otp')) {
            $setting->otp_enabled = true;
        }
        $setting->save();

        $savedToken = (string) $setting->api_token;
        $masked = strlen($savedToken) > 8
            ? substr($savedToken, 0, 4) . str_repeat('*', max(4, strlen($savedToken) - 8)) . substr($savedToken, -4)
            : '********';

        $this->info('SMS Settings updated:');
        $this->line('  provider: ' . $setting->provider);
        $this->line('  token: ' . $masked . ' (len=' . strlen($savedToken) . ')');
        $this->line('  sms_enabled: ' . ($setting->sms_enabled ? 'true' : 'false'));
        $this->line('  otp_enabled: ' . ($setting->otp_enabled ? 'true' : 'false'));

        try {
            $service = new GreenWebSmsService();
            $balance = $service->checkBalance();
            $this->info('GreenWeb Balance: ' . json_encode($balance, JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            $this->warn('Balance check error: ' . $e->getMessage());
        }

        return self::SUCCESS;
    }
}
