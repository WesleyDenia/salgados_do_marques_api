<?php

namespace App\Http\Controllers\Api\V1;

use App\Contracts\Notifications\WhatsAppClient;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminOperationalSettingsUpdateRequest;
use App\Models\ActivityLog;
use App\Models\Setting;
use App\Models\Order;
use App\Models\Store;
use App\Services\FryingAdvanceLimitService;
use App\Services\PlanningSlotCapacityService;
use App\Services\SettingService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdminOperationalSettingsController extends Controller
{
    private const SETTINGS_VERSION_KEY = 'SETTINGS_VERSION';

    public const DEFAULT_SETTINGS = [
        'ORDER_START_TIME' => '12:00',
        'ORDER_END_TIME' => '20:00',
        'ORDER_MINIMUM_MINUTES' => 30,
        'ORDER_CANCEL_MINUTES' => 60,
        'ORDER_SCHEDULING_WINDOW_DAYS' => 14,
        'FRYING_MAX_ADVANCE_MINUTES' => 0,
        'ORDER_SLOT_MODE' => PlanningSlotCapacityService::SLOT_MODE_PERIOD,
        'WHATSAPP_ORDER_TO' => '',
    ];

    public function __construct(protected SettingService $settingService) {}

    public function show()
    {
        $keys = array_keys(self::DEFAULT_SETTINGS);
        $keys[] = self::SETTINGS_VERSION_KEY;

        $settings = Setting::whereIn('key', $keys)->get()->pluck('value', 'key')->all();

        foreach (self::DEFAULT_SETTINGS as $key => $default) {
            if (! array_key_exists($key, $settings)) {
                $settings[$key] = $default;
            }
        }

        $settings[self::SETTINGS_VERSION_KEY] = (int) ($settings[self::SETTINGS_VERSION_KEY] ?? 1);
        $settings['ORDER_MINIMUM_MINUTES'] = (int) $settings['ORDER_MINIMUM_MINUTES'];
        $settings['ORDER_CANCEL_MINUTES'] = (int) $settings['ORDER_CANCEL_MINUTES'];
        $settings['ORDER_SCHEDULING_WINDOW_DAYS'] = (int) $settings['ORDER_SCHEDULING_WINDOW_DAYS'];
        $settings['FRYING_MAX_ADVANCE_MINUTES'] = (int) $settings['FRYING_MAX_ADVANCE_MINUTES'];
        $settings['ORDER_SLOT_MODE'] = (string) $settings['ORDER_SLOT_MODE'];
        $settings['WHATSAPP_ORDER_TO'] = (string) ($settings['WHATSAPP_ORDER_TO'] ?? '');

        return response()->json($settings);
    }

    public function update(AdminOperationalSettingsUpdateRequest $request)
    {
        $data = $request->validated();
        $allowFryingException = (bool) ($data['allow_frying_limit_exception'] ?? false);
        unset($data['allow_frying_limit_exception']);
        $submittedVersion = (int) $data['version'];
        unset($data['version']);

        $user = $request->user();
        $changes = $this->mutateSettings($submittedVersion, function () use ($data, $user, $allowFryingException): array {
            $changes = [];

            if (array_key_exists('FRYING_MAX_ADVANCE_MINUTES', $data)) {
                Store::query()->orderBy('id')->lockForUpdate()->get();
                $newLimit = (int) $data['FRYING_MAX_ADVANCE_MINUTES'] * 60;
                $oldLimit = max(0, (int) ($this->settingService->findRecord('FRYING_MAX_ADVANCE_MINUTES')?->value ?? 0)) * 60;
                if ($newLimit > 0 && ($oldLimit === 0 || $newLimit < $oldLimit) && ! $allowFryingException) {
                    $timezone = (string) $this->settingService->get('ORDER_TIMEZONE', 'Europe/Lisbon');
                    $today = now($timezone)->startOfDay();
                    $orders = Order::query()->with('store')->whereIn('status', ['placed', 'accepted', 'ready', 'preparing'])
                        ->where(fn ($query) => $query->whereDate('pickup_date', '>=', $today->format('Y-m-d'))
                            ->orWhere(fn ($legacy) => $legacy->whereNull('pickup_date')->where('scheduled_at', '>=', $today->copy()->utc())))
                        ->get();
                    $groups = $orders->filter(fn (Order $order) => $order->store !== null && $order->pickupDateForDisplay($timezone) !== null)
                        ->unique(fn (Order $order) => $order->store_id.':'.$order->pickupDateForDisplay($timezone));
                    $limitService = app(FryingAdvanceLimitService::class);
                    foreach ($groups as $order) {
                        foreach ($limitService->snapshot($order->pickupDateForDisplay($timezone), $order->store, force: true) as $orderId => $seconds) {
                            if ($seconds >= $newLimit && ($oldLimit === 0 || $seconds < $oldLimit)) {
                                throw ValidationException::withMessages(['allow_frying_limit_exception' => sprintf('A encomenda #%d ultrapassa o novo limite. Autorize a exceção para continuar.', $orderId)]);
                            }
                        }
                    }
                }
            }

            foreach ($data as $key => $value) {
                $record = $this->settingService->findRecord($key);
                $oldValue = $record?->value;

                if ($oldValue != $value) {
                    $this->settingService->set($key, $value);
                    $changes[$key] = [
                        'old' => $oldValue,
                        'new' => $value,
                    ];
                }
            }

            if ($changes !== []) {
                ActivityLog::create([
                    'user_id' => $user?->id,
                    'subject_type' => 'Setting',
                    'action' => 'update_operational_settings',
                    'payload' => $changes,
                ]);
            }

            return $changes;
        });

        return response()->json([
            'message' => 'Configurações operacionais atualizadas com sucesso',
            'changes_count' => count($changes),
        ]);
    }

    public function reset(Request $request)
    {
        $validated = $request->validate([
            'version' => ['required', 'integer'],
        ]);
        $user = $request->user();
        $changes = $this->mutateSettings((int) $validated['version'], function () use ($user): array {
            $changes = [];
            foreach (self::DEFAULT_SETTINGS as $key => $value) {
                $record = $this->settingService->findRecord($key);
                $oldValue = $record?->value;

                if ($oldValue != $value) {
                    $this->settingService->set($key, $value);
                    $changes[$key] = [
                        'old' => $oldValue,
                        'new' => $value,
                    ];
                }
            }

            if ($changes !== []) {
                ActivityLog::create([
                    'user_id' => $user?->id,
                    'subject_type' => 'Setting',
                    'action' => 'reset_operational_settings',
                    'payload' => $changes,
                ]);
            }

            return $changes;
        });

        return response()->json([
            'message' => 'Configurações restauradas para os padrões',
            'changes_count' => count($changes),
        ]);
    }

    public function testWhatsApp(Request $request, WhatsAppClient $whatsAppClient)
    {
        $validated = $request->validate([
            'number' => ['required', 'string', 'regex:'.AdminOperationalSettingsUpdateRequest::WHATSAPP_RECIPIENT_REGEX],
        ]);
        $number = trim($validated['number']);

        $success = $whatsAppClient->sendMessage(
            $number,
            'Teste de conexão de governação operacional Salgados do Marquês.'
        );

        return response()->json([
            'success' => $success,
            'message' => $success ? 'Mensagem de teste enviada com sucesso.' : ($whatsAppClient->lastError() ?: 'Falha ao enviar mensagem de teste.'),
        ]);
    }

    protected function mutateSettings(int $submittedVersion, callable $callback): array
    {
        $changes = [];

        DB::transaction(function () use ($submittedVersion, $callback, &$changes): void {
            Store::query()->orderBy('id')->lockForUpdate()->get();
            Setting::query()->firstOrCreate(
                ['key' => self::SETTINGS_VERSION_KEY],
                ['value' => '1', 'type' => 'integer', 'editable' => true]
            );

            $versionRecord = Setting::query()
                ->where('key', self::SETTINGS_VERSION_KEY)
                ->lockForUpdate()
                ->firstOrFail();

            $currentVersion = (int) $versionRecord->value;

            if ($submittedVersion !== $currentVersion) {
                throw new HttpResponseException(response()->json([
                    'error' => 'CONCURRENCY_ERROR',
                    'message' => 'As configurações foram alteradas por outro utilizador. Por favor, recarregue a página.',
                ], 409));
            }

            $changes = $callback();

            if ($changes !== []) {
                $versionRecord->value = (string) ($currentVersion + 1);
                $versionRecord->type = $versionRecord->type ?: 'integer';
                $versionRecord->editable = $versionRecord->editable ?? true;
                $versionRecord->save();

                Cache::forget('setting_'.self::SETTINGS_VERSION_KEY);
            }
        });

        return $changes;
    }
}
