<?php

/*
|--------------------------------------------------------------------------
| Source by jhonroot
|--------------------------------------------------------------------------
| * Facebook : https://fb.me/jhonroott  
| * Whatsapp : https://wa.me/6285349680016  
| * Telegram : https://t.me/jhonroott   
| * Web      : www.jhonroot.dev
|--------------------------------------------------------------------------
*/

namespace App\Http\Controllers\Admin;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Admin\AdminActivityLog;
use App\Enums\Admin\Admin as AdminEnum;
use App\Models\Admin\Admin;
use App\Models\Admin\AdminRole;
use App\Models\Locale;
use App\Services\Admin\Admin\GroupService;
use Exception;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class LocaleController extends Controller implements HasMiddleware
{

    public static function middleware(): array
    {
        return [
            new Middleware('precognitive', only: ['store', 'update']),
        ];
    }

    public function index(Request $request)
    {
        abort_unless(auth('admin')->user()->group->is_primary, 403);
        if ($request->has('page')) {
            // $tableItems = Admin::with('adminRole')->withTrashed()->when($request->input(), function ($query) use ($request) {
            $tableItems = Locale::withTrashed()->when($request->input(), function ($query) use ($request) {
                if ($request->filled('filter.created_at.start') && $request->filled('filter.created_at.end')) {
                    $query->whereDate('created_at', '>=', date('Y-m-d', strtotime($request->input('filter.created_at.start'))));
                    $query->whereDate('created_at', '<=', date('Y-m-d', strtotime($request->input('filter.created_at.end'))));
                } elseif ($request->filled('filter.created_at.start') && !$request->filled('filter.created_at.end')) {
                    $query->whereDate('created_at', date('Y-m-d', strtotime($request->input('filter.created_at.start'))));
                }
                if ($request->filled('filter.updated_at.start') && $request->filled('filter.updated_at.end')) {
                    $query->whereDate('updated_at', '>=', date('Y-m-d', strtotime($request->input('filter.updated_at.start'))));
                    $query->whereDate('updated_at', '<=', date('Y-m-d', strtotime($request->input('filter.updated_at.end'))));
                } elseif ($request->filled('filter.updated_at.start') && !$request->filled('filter.updated_at.end')) {
                    $query->whereDate('updated_at', date('Y-m-d', strtotime($request->input('filter.updated_at.start'))));
                }
                if ($request->input('filter.search')) {
                    $query->where(function ($query) use ($request) {
                        $query->whereAny([
                            'id',
                            'currency_code',
                            'currency_symbol',
                            'language_name',
                        ], 'LIKE', '%' . ($request->input('filter.search')) . '%');
                    });
                }
            })->orderBy($request->input('order.column'), $request->input('order.direction'))->paginate($request->input('length'))->onEachSide(1);
            $tableItems->getCollection()->transform(function ($item) {
                $item->setVisible(array_merge($item->getVisible(), ['status', 'usd_rate_buy', 'kurs_tengah', 'kurs_source', 'kurs_synced_at', 'kurs_auto']));
                return $item;
            });
            return response()->json([
                'status'  => true,
                'data'    => $tableItems,
            ]);
        }
        return inertia('admin/locale/index', [
            'pageProps' => Inertia::defer(
                fn() => []
            )
        ]);
    }

    public function store(LocaleRequest $request)
    {
        abort_unless(auth('admin')->user()->group->is_primary, 403);
        $insertData = Locale::create([
            'currency_code'    => escape_input($request->input('locale.currency_code')),
            'currency_symbol'  => escape_input($request->input('locale.currency_symbol')),
            'language_name'    => escape_input($request->input('locale.language_name')),
            'usd_rate'         => escape_input($request->input('locale.usd_rate')),
            'usd_rate_buy'     => escape_input($request->input('locale.usd_rate_buy')),
            'kurs_auto'        => $request->boolean('locale.kurs_auto') ? '1' : '0',
            'locale'           => Str::lower(escape_input($request->input('locale.currency_code'))),
            'locale_code'      => Str::lower(escape_input($request->input('locale.currency_code'))),
        ]);
        $insertActivityLog =  AdminActivityLog::create([
            'admin_id'   => auth('admin')->user()->id,
            'ip_address' => request()->ip(),
            'user_agent' => request()->header('User-Agent'),
            'content_key'  => 'admin/common:log.create-successful',
            'content_params'  => (object) [
                'item' => 'common:labels.currency',
                'id' => $insertData->id,
            ],
            'updated_columns'  => (object) get_updated_columns([], $insertData->getChanges()),
        ]);
        return response()->json([
            'status'  => true,
            'message' => __('admin/common.toast.create_successful', [
                'item' => __('common.labels.currency'),
                'id' => $insertData->id,
            ]),
        ]);
    }

    public function update(Locale $target, LocaleRequest $request)
    {
        abort_unless(auth('admin')->user()->group->is_primary, 403);
        $credentials = [
            'usd_rate'     => escape_input($request->input('locale.usd_rate')),
            'usd_rate_buy' => escape_input($request->input('locale.usd_rate_buy')),
            'kurs_auto'    => $request->boolean('locale.kurs_auto') ? '1' : '0',
        ];
        $updateData = $target->update($credentials);
        if ($target->wasChanged()) {
            $insertActivityLog =  AdminActivityLog::create([
                'admin_id'   => auth('admin')->user()->id,
                'ip_address' => request()->ip(),
                'user_agent' => request()->header('User-Agent'),
                'content_key'  => 'admin/common:log.update-successful',
                'content_params'  => (object) [
                    'item' => 'common:labels.currency',
                    'id' => $target->id,
                ],
                'updated_columns'  => (object) get_updated_columns($target->getPrevious(), $target->getChanges()),
            ]);
        }
        return response()->json([
            'status'  => true,
            'message' => __('admin/common.toast.update_successful', [
                'item' => __('common.labels.currency'),
                'id' => $target->id,
            ]),
        ]);
    }

    public function action($action, Request $request)
    {
        abort_unless(auth('admin')->user()->group->is_primary, 403);
        $ids = $request->input('id', []);
        if (!is_array($ids) || empty($ids)) {
            return response()->json([
                'status'  => false,
                'message' => __('common.toast.invalid_id'),
            ], 400);
        }
        if ($action === 'trash') $targets = Admin::whereIn('id', $ids)->withoutTrashed()->get();
        if (in_array($action, ['restore', 'destroy'])) {
            $targets = Admin::whereIn('id', $ids)->onlyTrashed()->get();
        }
        if ($targets->isEmpty()) {
            return response()->json([
                'status'  => false,
                'message' => __('common.empty.no_data_found'),
            ], 404);
        }
        foreach ($targets as $target) {
            try {
                switch ($action) {
                    case 'trash':
                        if ($target->delete()) {
                            AdminActivityLog::create([
                                'admin_id'   => auth('admin')->user()->id,
                                'ip_address' => request()->ip(),
                                'user_agent' => request()->header('User-Agent'),
                                'content_key'  => 'admin/common:log.trash-successful',
                                'content_params'  => (object) [
                                    'item' => 'admin/common:labels.admin',
                                    'id' => $target->id,
                                ],
                            ]);
                        }
                        break;
                    case 'restore':
                        if ($target->trashed() && $target->restore()) {
                            AdminActivityLog::create([
                                'admin_id'   => auth('admin')->user()->id,
                                'ip_address' => request()->ip(),
                                'user_agent' => request()->header('User-Agent'),
                                'content_key'  => 'admin/common:log.restore-successful',
                                'content_params'  => (object) [
                                    'item' => 'admin/common:labels.admin',
                                    'id' => $target->id,
                                ],
                            ]);
                        }
                        break;
                    case 'destroy':
                        if ($target->delete() && $target->forceDelete()) {
                            AdminActivityLog::create([
                                'admin_id'   => auth('admin')->user()->id,
                                'ip_address' => request()->ip(),
                                'user_agent' => request()->header('User-Agent'),
                                'content_key'  => 'admin/common:log.destroy-successful',
                                'content_params'  => (object) [
                                    'item' => 'admin/common:labels.admin',
                                    'id' => $target->id,
                                ],
                            ]);
                        }
                        break;
                    default:
                        break;
                }
            } catch (Exception $e) {
                return response()->json([
                    'status'  => false,
                    'message' => __('common.toast.exception')
                ], 500);
            }
        }
        return response()->json([
            'status'  => true,
            'message' => __("admin/common.toast.{$action}_successful", [
                'item' => __('admin/common.labels.admin'),
                'id' => implode(', ', $ids),
            ]),
        ]);
    }

    public function switch($columnName, $columnValue, Request $request)
    {
        abort_unless(auth('admin')->user()->group->is_primary, 403);
        $ids = $request->input('id', []);
        if (!is_array($ids) || empty($ids)) {
            return response()->json([
                'status'  => false,
                'message' => __('common.toast.invalid_id'),
            ], 400);
        }
        if ($columnName !== 'status') {
            return response()->json([
                'status'  => false,
                'message' => __('common.toast.exception'),
            ], 422);
        }
        $targets = Locale::whereIn('id', $ids)->get();
        if ($targets->isEmpty()) {
            return response()->json([
                'status'  => false,
                'message' => __('common.empty.no_data_found'),
            ], 404);
        }
        $columnNameLabel = 'status';
        if ((string) $columnValue === '0') {
            $targetsToDisable = $targets->filter(fn($target) => $target->status != $columnValue);
            foreach ($targetsToDisable as $target) {
                if ((float) $target->usd_rate == 1.0) {
                    return response()->json([
                        'status'  => false,
                        'message' => __('admin/common.toast.locale_base_locked'),
                    ], 422);
                }
            }
            $remainingActive = Locale::where('status', '1')
                ->whereNotIn('id', $targetsToDisable->pluck('id')->all())
                ->count();
            if ($remainingActive < 1 && $targetsToDisable->isNotEmpty()) {
                return response()->json([
                    'status'  => false,
                    'message' => __('admin/common.toast.locale_last_active_locked'),
                ], 422);
            }
        }
        foreach ($targets as $target) {
            $from = $target->status;
            if ($from != $columnValue) {
                $target->update(['status' => $columnValue]);
                AdminActivityLog::create([
                    'admin_id'   => auth('admin')->user()->id,
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->header('User-Agent'),
                    'content_key'  => 'admin/common:log.switch-successful',
                    'content_params'  => (object) [
                        'item' => 'common:labels.currency',
                        'id' => $target->id,
                        'column' => 'common:labels.' . $columnNameLabel . '',
                        'from' => $from,
                        'to' => $columnValue,
                    ],
                    'updated_columns'  => (object) get_updated_columns($target->getPrevious(), $target->getChanges()),
                ]);
            }
        }
        return response()->json([
            'status'  => true,
            'message' => __('admin/common.toast.switch_successful', [
                'item' => __('common.labels.currency'),
                'id' => implode(', ', $ids),
                'column' => __('common.labels.' . $columnNameLabel . ''),
            ]),
        ]);
    }

    /**
     * Memicu kurs:sync manual dari tombol Sync di halaman /admin/locales.
     * Opsi --locale bila dikirim (menguji satu locale), tanpa opsi = semua locale.
     */
    public function syncKurs(Request $request)
    {
        abort_unless(auth('admin')->user()->group->is_primary, 403);

        try {
            $localeCode = $request->input('locale');
            ob_start();
            $exitCode = \Illuminate\Support\Facades\Artisan::call(
                'kurs:sync',
                $localeCode ? ['--locale' => (string) $localeCode] : []
            );
            $output = trim(ob_get_clean());

            $synced = Locale::whereNotNull('kurs_synced_at')->count();

            return response()->json([
                'status'  => $exitCode === 0,
                'message' => $exitCode === 0
                    ? __('admin/common.toast.kurs_sync_successful')
                    : __('admin/common.toast.kurs_sync_failed'),
                'output'  => $output,
                'synced'  => $synced,
            ], $exitCode === 0 ? 200 : 500);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => __('admin/common.toast.kurs_sync_failed'),
            ], 500);
        }
    }
}

class LocaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth('admin')->user()->group->is_primary;
    }

    public function rules(Request $request)
    {
        $id = $this->route('target')->id ?? null;
        return [
            'locale.usd_rate' => [
                'required',
                'numeric',
            ],
            'locale.usd_rate_buy' => [
                'nullable',
                'numeric',
                'min:0',
            ],
            'locale.currency_code' => [
                'required',
                'string',
                'max:3',
            ],
            'locale.currency_symbol' => [
                'required',
                'string',
                'max:10',
            ],
            'locale.language_name' => [
                'required',
                'string',
                'max:100',
            ],
        ];
    }

    public function attributes()
    {
        return [
            'locale.usd_rate' => 'USD Rate',
            'locale.usd_rate_buy' => 'USD Buy Rate',
            'locale.currency_code' => 'Currency Code',
            'locale.currency_symbol' => 'Currency Symbol',
            'locale.language_name' => 'Language Name',
        ];
    }
}
