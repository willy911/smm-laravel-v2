import AppLayout from '@/components/layouts/app-layout';
import { Badge } from '@/components/ui/badge';
import { Button, buttonVariants } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import InputMask from '@/components/ui/input-mask';
import { Label } from '@/components/ui/label';
import { ScrollArea } from '@/components/ui/scroll-area';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { toast } from '@/hooks/use-toast';
import { cn, createCurrencyFormatter } from '@/lib/utils';
import { Link, usePage } from '@inertiajs/react';
import axios from 'axios';
import { ArrowLeft, Loader2 } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
// CSS statis aman diimpor di atas: urutan evaluasi CSS tidak bergantung pada global jQuery.
import 'select2/dist/css/select2.min.css';

// Nilai sentinel untuk Radix Select (SelectItem tidak boleh memakai value string kosong).
const ALL_CATEGORIES = '__all_categories__';
const EMPTY_CATEGORIES = '__empty_categories__';

// Batas aman jumlah layanan yang boleh ditambahkan sekaligus.
const MAX_SELECTION = 200;

function safeText(value) {
    if (value === null || value === undefined) return '';
    return typeof value === 'object' ? JSON.stringify(value) : String(value);
}

// jQuery + Select2 dimuat DINAMIS: UMD/CJS select2 membaca instance jQuery
// dari global (window.jQuery / require('jquery')) saat evaluasi, sehingga
// global wajib ditetapkan sebelum `import('select2')` jalan — import statis
// berurutan bisa membuat $.fn.select2 undefined. Promise di-cache modul
// agar filter kategori dan combobox dialog memakai instance $ yang sama.
let select2JQueryPromise = null;

function loadSelect2() {
    if (!select2JQueryPromise) {
        select2JQueryPromise = (async () => {
            const { default: $ } = await import('jquery');
            window.jQuery = $;
            window.$ = $;
            const select2Module = await import('select2');
            if ($.fn.select2) return $;
            // Bundler dapat mengevaluasi select2 dengan salinan jQuery lain
            // dari resolusi require('jquery') internalnya; bila instance itulah
            // yang sudah memiliki plugin, pakai instance tersebut agar konsisten.
            const moduleDefault = select2Module.default;
            if (moduleDefault && moduleDefault.fn && moduleDefault.fn.select2) {
                window.jQuery = moduleDefault;
                window.$ = moduleDefault;
                return moduleDefault;
            }
            // Pada bundle CJS murni, default import select2 adalah fungsi
            // registrasi yang belum dipanggil bundler — panggil dengan $ kita.
            if (typeof moduleDefault === 'function') {
                moduleDefault(window, $);
                if ($.fn.select2) return $;
            }
            return $;
        })();
    }
    return select2JQueryPromise;
}

// Kaitkan <select> native dengan Select2.
// - Perubahan dari Select2 dibaca lewat handler `change` jQuery langsung
//   (bukan hanya React onChange, yang bisa terlewat saat jQuery mengubah
//   value secara programatik); React onChange tetap dipasang di JSX sebagai
//   fallback bila select2 gagal dimuat.
// - Perubahan `value` dari luar (mis. reset saat provider diganti) disinkronkan
//   dengan trigger `change.select2` — namespace khusus select2 untuk refresh
//   tampilan tanpa memicu ulang handler `change` aplikasi.
// - `disabled` mengikuti atribut native <select>: MutationObserver internal
//   select2 menyinkronkannya ke tampilan.
// - Perubahan placeholder / reinitializeKey menghancurkan & membangun ulang
//   select2 (cleanup destroy) agar tidak ada opsi lama yang basi.
function useSelect2({ placeholder, inDialog = false, value, onChange, reinitializeKey = '' }) {
    const selectRef = useRef(null);
    const jqueryRef = useRef(null);
    const readyRef = useRef(false);
    const onChangeRef = useRef(onChange);

    useEffect(() => {
        onChangeRef.current = onChange;
    });

    useEffect(() => {
        const el = selectRef.current;
        if (!el) return undefined;

        let cancelled = false;
        let $instance = null;
        let initialized = false;
        let changeHandler = null;

        (async () => {
            const $ = await loadSelect2();
            if (cancelled || !el.isConnected) return;
            $instance = $;
            jqueryRef.current = $;
            const dropdownParent = inDialog ? el.closest('[data-slot="dialog-content"]') || document.body : document.body;
            // Nilai <select> yang dikendalikan React (termasuk perubahan selama
            // loading) sudah tertera di DOM saat init, jadi terbaca apa adanya.
            $(el).select2({
                placeholder,
                allowClear: false,
                width: '100%',
                dropdownParent,
            });
            initialized = true;
            readyRef.current = true;
            changeHandler = () => {
                onChangeRef.current($(el).val() ?? '');
            };
            $(el).on('change', changeHandler);
        })().catch(() => {
            // Gagal memuat select2: <select> native tetap berfungsi tanpa search.
        });

        return () => {
            cancelled = true;
            readyRef.current = false;
            if ($instance && initialized) {
                if (changeHandler) $instance(el).off('change', changeHandler);
                $instance(el).select2('destroy');
            }
        };
    }, [placeholder, inDialog, reinitializeKey]);

    useEffect(() => {
        const el = selectRef.current;
        const $ = jqueryRef.current;
        if (!el || !$ || !readyRef.current) return;
        if (String(el.value) !== String(value ?? '')) {
            el.value = value ?? '';
        }
        $(el).trigger('change.select2');
    }, [value]);

    return selectRef;
}

function CategoryCombobox({ value, options, onChange }) {
    const selectRef = useSelect2({
        placeholder: 'Pilih kategori lokal...',
        inDialog: true,
        value: String(value ?? ''),
        onChange,
    });

    return (
        <select
            ref={selectRef}
            className="w-full"
            value={String(value ?? '')}
            onChange={(event) => onChange(event.target.value)}
            aria-label="Kategori Lokal"
        >
            <option value="" />
            {options.map((option) => (
                <option key={String(option.value)} value={String(option.value)}>
                    {safeText(option.label)}
                </option>
            ))}
        </select>
    );
}

function createEmptyForm() {
    return {
        service_category_id: '',
        name: '',
        description: '',
        // Nilai internal (USD-ekuivalen) — kontrak harga aplikasi.
        original_price: '',
        profit: 0,
        // Nilai tampil di mata uang admin (hanya untuk input).
        display_original_price: '',
        display_profit: '',
        min: '',
        max: '',
        type: 'primary',
        is_refill: false,
        is_cancel: false,
        is_auto_update_price: true,
    };
}

function createEmptyBulkForm() {
    return {
        service_category_id: '',
        profit_value: 0,
    };
}

export default function Single({ pageProps }) {
    const { locales } = usePage().props;
    const { i18n } = useTranslation();
    const formatCurrency = createCurrencyFormatter(locales, i18n.language);

    // Rasio tampil = usd_rate locale aktif / usd_rate mata uang dasar.
    // Nilai internal aplikasi (kolom price/original_price/profit) selalu
    // ekuivalen USD; input admin ditampilkan dalam mata uang locale-nya,
    // sama seperti halaman form layanan lain.
    const activeLocale = (locales || []).find((item) => item.locale === i18n.language);
    const baseLocale = (locales || []).find((item) => parseFloat(item.usd_rate) === 1.0);
    const displayRate = activeLocale && baseLocale ? (parseFloat(activeLocale.usd_rate) || 1) / (parseFloat(baseLocale.usd_rate) || 1) : 1;
    const displayPrefix = activeLocale?.currency_symbol ? `${activeLocale.currency_symbol} ` : '';

    const providers = pageProps?.serviceProviders || [];
    const localCategories = pageProps?.serviceCategories || [];
    const types = pageProps?.types || [];
    const typeOptions = types.length > 0 ? types : [{ value: 'primary', label: 'Primary' }];

    const [providerId, setProviderId] = useState('');
    const [category, setCategory] = useState('');
    const [categoryOptions, setCategoryOptions] = useState([]);
    const [categoriesLoading, setCategoriesLoading] = useState(false);

    const [loading, setLoading] = useState(false);
    const [storeLoading, setStoreLoading] = useState(false);
    const [bulkLoading, setBulkLoading] = useState(false);
    const [services, setServices] = useState([]);
    const [profitConfig, setProfitConfig] = useState({ type: 'percentage', value: 0 });

    const [selectedIds, setSelectedIds] = useState(() => new Set());
    const [dialogOpen, setDialogOpen] = useState(false);
    const [dialogMode, setDialogMode] = useState('single');
    const [selectedService, setSelectedService] = useState(null);
    const [form, setForm] = useState(createEmptyForm);
    const [bulkForm, setBulkForm] = useState(createEmptyBulkForm);

    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(50);

    const selectedProvider = providers.find((option) => String(option.value) === String(providerId));

    const totalPages = Math.max(1, Math.ceil(services.length / pageSize));
    const currentPage = Math.min(page, totalPages);

    const paginatedServices = useMemo(() => {
        const start = (currentPage - 1) * pageSize;
        return services.slice(start, start + pageSize);
    }, [services, currentPage, pageSize]);

    const selectedServices = useMemo(() => services.filter((item) => selectedIds.has(String(item.service_id))), [services, selectedIds]);

    const isAllOnPageSelected = paginatedServices.length > 0 && paginatedServices.every((item) => selectedIds.has(String(item.service_id)));
    const selectedOnPageCount = paginatedServices.filter((item) => selectedIds.has(String(item.service_id))).length;
    const headerCheckboxState = isAllOnPageSelected ? true : selectedOnPageCount > 0 ? 'indeterminate' : false;

    const selectedTypeLabel = typeOptions.find((option) => String(option.value) === String(form.type))?.label ?? safeText(form.type);
    const getTypeLabel = (value) => typeOptions.find((option) => String(option.value) === String(value))?.label ?? safeText(value);

    const updateForm = (key, value) => setForm((previous) => ({ ...previous, [key]: value }));
    const updateBulkForm = (key, value) => setBulkForm((previous) => ({ ...previous, [key]: value }));

    const clearSelection = () => setSelectedIds(new Set());

    // Selalu pakai functional updater agar klik beruntun (atau select-all tepat
    // setelah klik baris) tidak kehilangan update karena closure state basi.
    const toggleSelect = (serviceId) => {
        const key = String(serviceId);
        let limitHit = false;

        setSelectedIds((previous) => {
            const next = new Set(previous);
            if (next.has(key)) {
                next.delete(key);
                return next;
            }
            if (next.size >= MAX_SELECTION) {
                limitHit = true;
                return previous;
            }
            next.add(key);
            return next;
        });

        if (limitHit) {
            toast({ variant: 'error', description: `Maksimal ${MAX_SELECTION} layanan sekali tambah.` });
        }
    };

    const toggleSelectAllOnPage = () => {
        const pageIds = paginatedServices.map((item) => String(item.service_id));
        let limitHit = false;

        setSelectedIds((previous) => {
            const next = new Set(previous);

            if (isAllOnPageSelected) {
                pageIds.forEach((id) => next.delete(id));
                return next;
            }

            pageIds.forEach((id) => {
                if (next.has(id)) return;
                if (next.size >= MAX_SELECTION) {
                    limitHit = true;
                    return;
                }
                next.add(id);
            });

            return next;
        });

        if (limitHit) {
            toast({ variant: 'error', description: `Maksimal ${MAX_SELECTION} layanan sekali tambah.` });
        }
    };

    const loadCategories = async (value) => {
        setCategoriesLoading(true);
        setCategoryOptions([]);
        try {
            const res = await axios.get(route('admin.services.fetch.single.list-category', value));
            if (res.data.status === false) {
                toast({ variant: 'error', description: res.data.message || 'Gagal memuat kategori provider.' });
            } else {
                setCategoryOptions(res.data.categories || []);
            }
        } catch (error) {
            const message = error.response?.data?.message;
            toast({
                variant: 'error',
                description: typeof message === 'string' ? message : 'Gagal memuat kategori provider.',
            });
        }
        setCategoriesLoading(false);
    };

    const handleProviderChange = (value) => {
        setProviderId(value);
        setServices([]);
        setCategory('');
        setCategoryOptions([]);
        setPage(1);
        setProfitConfig({ type: 'percentage', value: 0 });
        clearSelection();
        loadCategories(value);
    };

    const handleCategoryChange = (value) => {
        if (value === EMPTY_CATEGORIES) return;
        setCategory(value === ALL_CATEGORIES ? '' : value);
        clearSelection();
    };

    const fetchServices = async () => {
        if (!providerId) {
            return toast({ variant: 'error', description: 'Pilih penyedia terlebih dahulu.' });
        }

        setLoading(true);
        setServices([]);
        setPage(1);
        clearSelection();
        try {
            // Backend hanya menerima provider_id + category; mata uang & kurs
            // mengikuti locale provider (kontrak harga internal = USD-ekuivalen).
            const res = await axios.post(route('admin.services.fetch.single.fetch-services'), {
                provider_id: providerId,
                category: category || '',
            });
            if (res.data.status) {
                toast({ variant: 'success', description: res.data.message });
                setServices(res.data.services || []);
                const config = res.data.profit_config;
                if (config && (config.type === 'percentage' || config.type === 'fixed')) {
                    setProfitConfig({ type: config.type, value: Number(config.value) || 0 });
                }
            } else {
                toast({ variant: 'error', description: res.data.message });
            }
        } catch (error) {
            const message = error.response?.data?.message;
            toast({
                variant: 'error',
                description: typeof message === 'string' ? message : 'Terjadi kesalahan saat mengambil layanan.',
            });
        }
        setLoading(false);
    };

    const openAddService = (item) => {
        setDialogMode('single');
        setSelectedService(item);
        const baseOriginal = Number(item.original_price) || 0;
        // Server sudah menghitung profit dari konfigurasi provider.
        const baseProfit = Number(item.profit) || 0;
        setForm({
            service_category_id: '',
            name: safeText(item.name),
            description: safeText(item.description),
            original_price: baseOriginal,
            profit: baseProfit,
            display_original_price: baseOriginal * displayRate,
            display_profit: baseProfit * displayRate,
            min: safeText(item.min),
            max: safeText(item.max),
            type: safeText(item.type) || 'primary',
            is_refill: item.is_refill === '1',
            is_cancel: item.is_cancel === '1',
            is_auto_update_price: true,
        });
        setDialogOpen(true);
    };

    const openBulkDialog = () => {
        if (selectedIds.size < 1) {
            return toast({ variant: 'error', description: 'Pilih minimal 1 layanan.' });
        }
        if (selectedIds.size > MAX_SELECTION) {
            return toast({ variant: 'error', description: `Maksimal ${MAX_SELECTION} layanan sekali tambah.` });
        }

        const configValue = Number(profitConfig.value) || 0;
        // Prefill mengikuti nilai konfigurasi provider; admin tetap boleh mengubahnya.
        // Tipe fixed: nilai input dianggap mata uang tampilan, dikonversi balik saat submit.
        setDialogMode('bulk');
        setSelectedService(null);
        setBulkForm({ service_category_id: '', profit_value: configValue });
        setDialogOpen(true);
    };

    const storeService = async () => {
        if (!form.service_category_id) {
            return toast({ variant: 'error', description: 'Pilih kategori lokal terlebih dahulu.' });
        }
        if (!String(form.name).trim()) {
            return toast({ variant: 'error', description: 'Nama layanan wajib diisi.' });
        }

        const originalPrice = Number(form.original_price);
        const profit = Number(form.profit);
        const min = Number(form.min);
        const max = Number(form.max);

        if (!Number.isFinite(originalPrice) || originalPrice < 0) {
            return toast({ variant: 'error', description: 'Harga harus berupa angka minimal 0.' });
        }
        if (!Number.isFinite(profit) || profit < 0) {
            return toast({ variant: 'error', description: 'Keuntungan harus berupa angka minimal 0.' });
        }
        if (String(form.min).trim() === '' || !Number.isFinite(min) || min < 0) {
            return toast({ variant: 'error', description: 'Minimal pesan harus berupa angka minimal 0.' });
        }
        if (String(form.max).trim() === '' || !Number.isFinite(max) || max <= 0) {
            return toast({ variant: 'error', description: 'Maksimal pesan harus berupa angka lebih dari 0.' });
        }

        setStoreLoading(true);
        try {
            const res = await axios.post(route('admin.services.fetch.single.store'), {
                provider_id: providerId,
                service_category_id: form.service_category_id,
                service_id: safeText(selectedService?.service_id),
                name: form.name,
                original_price: originalPrice,
                profit,
                // Server tetap menghitung harga final (original + profit); dikirim
                // agar cocok dengan validasi & semantik form layanan lain.
                price: originalPrice + profit,
                min,
                max,
                description: form.description,
                type: form.type,
                is_refill: form.is_refill ? '1' : '0',
                is_cancel: form.is_cancel ? '1' : '0',
                is_auto_update_price: form.is_auto_update_price ? 1 : 0,
            });
            if (res.data.status) {
                toast({ variant: 'success', description: res.data.message });
                setDialogOpen(false);
                clearSelection();
            } else {
                toast({ variant: 'error', description: res.data.message || 'Gagal menyimpan layanan.' });
            }
        } catch (error) {
            const message = error.response?.data?.message;
            toast({
                variant: 'error',
                description: typeof message === 'string' ? message : 'Gagal menyimpan layanan.',
            });
        }
        setStoreLoading(false);
    };

    const storeBulk = async () => {
        if (!bulkForm.service_category_id) {
            return toast({ variant: 'error', description: 'Pilih kategori lokal terlebih dahulu.' });
        }
        if (selectedIds.size < 1) {
            return toast({ variant: 'error', description: 'Pilih minimal 1 layanan.' });
        }

        const typedProfit = Number(bulkForm.profit_value);
        if (!Number.isFinite(typedProfit) || typedProfit < 0) {
            return toast({ variant: 'error', description: 'Keuntungan harus berupa angka minimal 0.' });
        }

        const isPercentage = profitConfig.type === 'percentage';
        const profitType = isPercentage ? 'percentage' : 'fixed';
        // Tipe fixed: input dalam mata uang tampilan, server menerima nilai internal.
        const profitValue = isPercentage ? typedProfit : typedProfit / (displayRate || 1);

        const items = services
            .filter((item) => selectedIds.has(String(item.service_id)))
            .map((item) => ({
                service_id: item.service_id,
                name: safeText(item.name),
                description: safeText(item.description),
                original_price: Number(item.original_price) || 0,
                min: item.min,
                max: item.max,
                type: safeText(item.type) || 'primary',
                is_refill: item.is_refill === '1' ? '1' : '0',
                is_cancel: item.is_cancel === '1' ? '1' : '0',
            }));

        if (items.length < 1) {
            return toast({ variant: 'error', description: 'Pilih minimal 1 layanan.' });
        }

        setBulkLoading(true);
        try {
            const res = await axios.post(route('admin.services.fetch.single.store-bulk'), {
                provider_id: providerId,
                service_category_id: bulkForm.service_category_id,
                profit_type: profitType,
                profit_value: profitValue,
                services: items,
            });

            const data = res.data || {};
            const created = Number(data.created) || 0;
            const skipped = Number(data.skipped) || 0;
            const failed = Number(data.failed) || 0;

            if (data.status === true || created > 0) {
                toast({ variant: 'success', description: data.message });
                const okIds = new Set((data.items || []).filter((item) => item.ok).map((item) => String(item.service_id)));
                if (okIds.size > 0) {
                    setServices((previous) => previous.filter((item) => !okIds.has(String(item.service_id))));
                }
                clearSelection();
                setDialogOpen(false);

                if (skipped > 0 || failed > 0) {
                    toast({
                        variant: 'error',
                        description: `${data.message} (dilewati: ${skipped}, gagal: ${failed})`,
                    });
                }
            } else {
                toast({ variant: 'error', description: data.message || 'Gagal menambahkan layanan.' });
            }
        } catch (error) {
            const message = error.response?.data?.message;
            toast({
                variant: 'error',
                description: typeof message === 'string' ? message : 'Gagal menambahkan layanan.',
            });
        }
        setBulkLoading(false);
    };

    // Nilai yang ditampilkan select kategori: '' (placeholder) bila belum ada
    // provider / sedang memuat, EMPTY bila provider tidak mengirim kategori,
    // selainnya kategori terpilih atau ALL bila state category masih ''.
    const categoryPlaceholder = !providerId ? 'Pilih provider dahulu' : categoriesLoading ? 'Memuat kategori...' : 'Pilih kategori...';
    const categorySelectValue =
        !providerId || categoriesLoading ? '' : categoryOptions.length === 0 ? EMPTY_CATEGORIES : category || ALL_CATEGORIES;

    const categorySelectRef = useSelect2({
        placeholder: categoryPlaceholder,
        value: categorySelectValue,
        onChange: handleCategoryChange,
        // Key di JSX me-remount <select> tiap provider berubah; key tambahan ini
        // memaksa destroy/re-init saat opsi selesai dimuat agar tidak ada opsi basi.
        reinitializeKey: `${providerId}:${categoryOptions.length}`,
    });

    const priceValue = Number(form.display_original_price);
    const profitValue = Number(form.display_profit);
    const totalPrice = (Number.isFinite(priceValue) ? priceValue : 0) + (Number.isFinite(profitValue) ? profitValue : 0);

    return (
        <AppLayout pageTitle="Fetch Layanan Single">
            <div className="mx-auto grid w-full grid-cols-12 items-start gap-4">
                <div className="col-span-12">
                    <Link href={route('admin.services.index')} className={buttonVariants({ variant: 'outline', size: 'sm' })}>
                        <ArrowLeft className="mr-2 h-4 w-4" /> Kembali
                    </Link>
                </div>

                <div className="col-span-12 lg:col-span-3">
                    <Card>
                        <CardHeader className="pb-4">
                            <CardTitle className="text-base">Filter Layanan</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <div className="grid gap-2">
                                <Label isRequired>Nama Provider</Label>
                                <Select value={providerId || undefined} onValueChange={handleProviderChange}>
                                    <SelectTrigger>
                                        <SelectValue placeholder="Pilih Provider..." />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {providers.map((option) => (
                                            <SelectItem key={option.value} value={String(option.value)}>
                                                {option.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="grid gap-2">
                                <Label isRequired>Kategori</Label>
                                <select
                                    key={providerId || '__no_provider__'}
                                    ref={categorySelectRef}
                                    className="w-full"
                                    value={categorySelectValue}
                                    disabled={!providerId || categoriesLoading}
                                    onChange={(event) => handleCategoryChange(event.target.value)}
                                    aria-label="Kategori"
                                >
                                    <option value="" />
                                    <option value={ALL_CATEGORIES}>Semua Kategori</option>
                                    {categoryOptions.map((option) => (
                                        <option key={String(option.value)} value={String(option.value)}>
                                            {safeText(option.label)}
                                        </option>
                                    ))}
                                    {!categoriesLoading && categoryOptions.length === 0 && (
                                        <option value={EMPTY_CATEGORIES} disabled>
                                            (provider tidak mengirim kategori)
                                        </option>
                                    )}
                                </select>
                                {categoriesLoading && (
                                    <span className="text-muted-foreground flex items-center gap-1 text-xs">
                                        <Loader2 className="h-3 w-3 animate-spin" /> Memuat kategori...
                                    </span>
                                )}
                            </div>

                            {selectedProvider && (
                                <div className="bg-muted/40 space-y-1 rounded-md border p-2 text-xs">
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="text-muted-foreground">Mata uang</span>
                                        <span className="font-medium">{selectedProvider.currency}</span>
                                    </div>
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="text-muted-foreground">Kurs</span>
                                        <span className="font-medium">{selectedProvider.rate}</span>
                                    </div>
                                    <p className="text-muted-foreground pt-1">
                                        Harga provider dikonversi otomatis ke nilai internal (ekuivalen USD).
                                    </p>
                                </div>
                            )}

                            <Button className="w-full" disabled={loading} onClick={fetchServices}>
                                {loading ? (
                                    <>
                                        <Loader2 className="mr-2 h-4 w-4 animate-spin" /> Mengambil...
                                    </>
                                ) : (
                                    'Ambil Layanan'
                                )}
                            </Button>
                        </CardContent>
                    </Card>
                </div>

                <div className="col-span-12 lg:col-span-9">
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 py-3">
                            <CardTitle className="text-base">Hasil</CardTitle>
                            {services.length > 0 && <span className="text-muted-foreground text-xs">{services.length} layanan</span>}
                        </CardHeader>
                        <CardContent className="p-0">
                            {services.length < 1 ? (
                                <div className="text-muted-foreground p-8 text-center">Belum ada data layanan.</div>
                            ) : (
                                <div className="flex h-full flex-col">
                                    <div className="bg-muted/30 flex flex-wrap items-center justify-between gap-2 border-y p-2 text-sm">
                                        <div className="flex items-center gap-2 px-2">
                                            <span className="text-muted-foreground">Baris per halaman:</span>
                                            <Select
                                                value={String(pageSize)}
                                                onValueChange={(value) => {
                                                    setPageSize(Number(value));
                                                    setPage(1);
                                                }}
                                            >
                                                <SelectTrigger size="sm" className="bg-background w-[80px]">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="50">50</SelectItem>
                                                    <SelectItem value="100">100</SelectItem>
                                                    <SelectItem value="200">200</SelectItem>
                                                    <SelectItem value="500">500</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="flex items-center gap-4 px-2">
                                            <span className="text-muted-foreground">
                                                Halaman {currentPage} dari {totalPages}
                                            </span>
                                            <div className="flex gap-1">
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-8"
                                                    disabled={currentPage <= 1}
                                                    onClick={() => setPage((previous) => Math.max(1, previous - 1))}
                                                >
                                                    Sebelumnya
                                                </Button>
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-8"
                                                    disabled={currentPage >= totalPages}
                                                    onClick={() => setPage((previous) => Math.min(totalPages, previous + 1))}
                                                >
                                                    Berikutnya
                                                </Button>
                                            </div>
                                        </div>
                                    </div>
                                    {selectedIds.size > 0 && (
                                        <div className="bg-primary/5 flex flex-wrap items-center justify-between gap-2 border-b px-3 py-2 text-sm">
                                            <span className="text-muted-foreground">{selectedIds.size} layanan dipilih</span>
                                            <div className="flex gap-2">
                                                <Button size="sm" onClick={openBulkDialog}>
                                                    Tambah Terpilih ({selectedIds.size})
                                                </Button>
                                                <Button size="sm" variant="outline" onClick={clearSelection}>
                                                    Batal pilih
                                                </Button>
                                            </div>
                                        </div>
                                    )}
                                    <ScrollArea className="h-[65vh]">
                                        <Table>
                                            <TableHeader className="bg-accent/50 sticky top-0 z-10">
                                                <TableRow>
                                                    <TableHead className="w-10">
                                                        <Checkbox checked={headerCheckboxState} onCheckedChange={toggleSelectAllOnPage} />
                                                    </TableHead>
                                                    <TableHead className="w-[100px]">ID Layanan</TableHead>
                                                    <TableHead>Nama</TableHead>
                                                    <TableHead className="w-[140px]">Harga</TableHead>
                                                    <TableHead className="w-[80px]">Min</TableHead>
                                                    <TableHead className="w-[80px]">Max</TableHead>
                                                    <TableHead className="w-[110px]">Aksi</TableHead>
                                                </TableRow>
                                            </TableHeader>
                                            <TableBody>
                                                {paginatedServices.map((item, index) => {
                                                    const isSelected = selectedIds.has(String(item.service_id));
                                                    return (
                                                        <TableRow
                                                            key={`service-${(currentPage - 1) * pageSize + index}`}
                                                            className={cn(isSelected && 'bg-primary/5')}
                                                        >
                                                            <TableCell onClick={(event) => event.stopPropagation()}>
                                                                <Checkbox
                                                                    checked={isSelected}
                                                                    onCheckedChange={() => toggleSelect(item.service_id)}
                                                                />
                                                            </TableCell>
                                                            <TableCell className="font-mono text-xs">{safeText(item.service_id)}</TableCell>
                                                            <TableCell className="max-w-[320px] truncate" title={safeText(item.name)}>
                                                                {safeText(item.name)}
                                                            </TableCell>
                                                            <TableCell>{formatCurrency(item.original_price)}</TableCell>
                                                            <TableCell>{safeText(item.min)}</TableCell>
                                                            <TableCell>{safeText(item.max)}</TableCell>
                                                            <TableCell>
                                                                <Button
                                                                    size="sm"
                                                                    variant="outline"
                                                                    className="h-7 text-xs"
                                                                    onClick={() => openAddService(item)}
                                                                >
                                                                    + Tambah
                                                                </Button>
                                                            </TableCell>
                                                        </TableRow>
                                                    );
                                                })}
                                            </TableBody>
                                        </Table>
                                    </ScrollArea>
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </div>
            </div>

            <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>{dialogMode === 'bulk' ? `Tambah ${selectedIds.size} Layanan` : 'Tambah Layanan'}</DialogTitle>
                        <DialogDescription>
                            {dialogMode === 'bulk' ? (
                                <>Tambahkan {selectedIds.size} layanan terpilih ke kategori lokal. Harga & tipe mengikuti data API provider.</>
                            ) : (
                                <>
                                    Layani dari provider {selectedProvider?.label || '-'} (ID API: {safeText(selectedService?.service_id) || '-'}).
                                </>
                            )}
                        </DialogDescription>
                    </DialogHeader>

                    {dialogMode === 'bulk' ? (
                        <div className="space-y-4">
                            <div className="grid gap-2">
                                <Label isRequired>Kategori Lokal</Label>
                                <CategoryCombobox
                                    value={bulkForm.service_category_id}
                                    options={localCategories}
                                    onChange={(value) => updateBulkForm('service_category_id', value)}
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label isRequired>Keuntungan</Label>
                                {profitConfig.type === 'percentage' ? (
                                    <InputMask
                                        min={0}
                                        suffix=" %"
                                        value={bulkForm.profit_value}
                                        onValueChange={(values) => updateBulkForm('profit_value', Number(values.floatValue) || 0)}
                                    />
                                ) : (
                                    <InputMask
                                        min={0}
                                        prefix={displayPrefix}
                                        value={bulkForm.profit_value}
                                        onValueChange={(values) => updateBulkForm('profit_value', Number(values.floatValue) || 0)}
                                    />
                                )}
                                <span className="text-muted-foreground text-xs">
                                    Mengikuti konfigurasi keuntungan provider ({profitConfig.value}
                                    {profitConfig.type === 'percentage' ? '%' : ''}).
                                </span>
                            </div>

                            <div className="grid gap-2">
                                <Label>Layanan Terpilih</Label>
                                <ScrollArea className="h-[240px] rounded-md border">
                                    <div className="divide-y">
                                        {selectedServices.map((item) => (
                                            <div
                                                key={`selected-${String(item.service_id)}`}
                                                className="flex items-start justify-between gap-2 p-2 text-xs"
                                            >
                                                <div className="min-w-0">
                                                    <div className="truncate font-medium" title={safeText(item.name)}>
                                                        {safeText(item.name)}
                                                    </div>
                                                    <div className="mt-1 flex flex-wrap items-center gap-1">
                                                        <Badge variant="outline">{getTypeLabel(item.type)}</Badge>
                                                        <Badge variant={item.is_refill === '1' ? 'green' : 'secondary'}>
                                                            Refill: {item.is_refill === '1' ? 'Ya' : 'Tidak'}
                                                        </Badge>
                                                        <Badge variant={item.is_cancel === '1' ? 'green' : 'secondary'}>
                                                            Cancel: {item.is_cancel === '1' ? 'Ya' : 'Tidak'}
                                                        </Badge>
                                                    </div>
                                                </div>
                                                <span className="shrink-0 font-semibold">{formatCurrency(item.original_price)}</span>
                                            </div>
                                        ))}
                                    </div>
                                </ScrollArea>
                            </div>
                        </div>
                    ) : (
                        <div className="space-y-4">
                            <div className="grid gap-2">
                                <Label isRequired>Kategori Lokal</Label>
                                <CategoryCombobox
                                    value={form.service_category_id}
                                    options={localCategories}
                                    onChange={(value) => updateForm('service_category_id', value)}
                                />
                            </div>

                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label>Provider</Label>
                                    <Input readOnly value={selectedProvider?.label || '-'} className="bg-muted/40" />
                                </div>
                                <div className="grid gap-2">
                                    <Label>API ID Layanan</Label>
                                    <Input readOnly value={safeText(selectedService?.service_id)} className="bg-muted/40 font-mono text-xs" />
                                </div>
                            </div>

                            <div className="grid gap-2">
                                <Label isRequired>Nama</Label>
                                <Input value={form.name} onChange={(event) => updateForm('name', event.target.value)} placeholder="Nama layanan" />
                            </div>

                            <div className="grid gap-2">
                                <Label>Deskripsi</Label>
                                <Textarea
                                    rows={3}
                                    value={form.description}
                                    onChange={(event) => updateForm('description', event.target.value)}
                                    placeholder="Deskripsi layanan"
                                />
                            </div>

                            <div className="grid gap-4 sm:grid-cols-3">
                                <div className="grid gap-2">
                                    <Label isRequired>Harga / K</Label>
                                    <InputMask
                                        min={0}
                                        prefix={displayPrefix}
                                        value={form.display_original_price}
                                        onValueChange={(values) => {
                                            const displayOriginal = Number(values.floatValue) || 0;
                                            const internalOriginal = displayOriginal / (displayRate || 1);
                                            const internalProfit = Number(form.profit) || 0;
                                            updateForm('display_original_price', displayOriginal);
                                            updateForm('original_price', internalOriginal);
                                            updateForm('display_profit', internalProfit * displayRate);
                                        }}
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label isRequired>Keuntungan</Label>
                                    <InputMask
                                        min={0}
                                        prefix={displayPrefix}
                                        value={form.display_profit}
                                        onValueChange={(values) => {
                                            const displayProfit = Number(values.floatValue) || 0;
                                            // Input profit berada dalam mata uang tampilan; simpan sebagai USD-ekuivalen.
                                            updateForm('display_profit', displayProfit);
                                            updateForm('profit', displayProfit / (displayRate || 1));
                                        }}
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label>Total</Label>
                                    <InputMask min={0} prefix={displayPrefix} value={totalPrice} readOnly className="bg-muted/40 font-semibold" />
                                </div>
                            </div>

                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label isRequired>Minimal Pesan</Label>
                                    <Input type="number" min="0" value={form.min} onChange={(event) => updateForm('min', event.target.value)} />
                                </div>
                                <div className="grid gap-2">
                                    <Label isRequired>Maksimal Pesan</Label>
                                    <Input type="number" min="1" value={form.max} onChange={(event) => updateForm('max', event.target.value)} />
                                </div>
                            </div>

                            <div className="grid gap-2">
                                <Label>Tipe Layanan</Label>
                                <Input readOnly value={selectedTypeLabel} className="bg-muted/40" />
                            </div>

                            <div className="grid gap-3 sm:grid-cols-3">
                                <div className="grid gap-2">
                                    <Label>Support Refill</Label>
                                    <div>
                                        <Badge variant={form.is_refill ? 'green' : 'secondary'}>
                                            {form.is_refill ? 'Didukung' : 'Tidak Didukung'}
                                        </Badge>
                                    </div>
                                </div>
                                <div className="grid gap-2">
                                    <Label>Support Cancel</Label>
                                    <div>
                                        <Badge variant={form.is_cancel ? 'green' : 'secondary'}>
                                            {form.is_cancel ? 'Didukung' : 'Tidak Didukung'}
                                        </Badge>
                                    </div>
                                </div>
                                <div className="flex items-center gap-2">
                                    <Checkbox
                                        id="is-auto-update-price"
                                        checked={form.is_auto_update_price}
                                        onCheckedChange={(checked) => updateForm('is_auto_update_price', checked === true)}
                                    />
                                    <Label htmlFor="is-auto-update-price" className="cursor-pointer">
                                        Otomatis Perbarui Harga (API)
                                    </Label>
                                </div>
                            </div>
                        </div>
                    )}

                    <DialogFooter className="mt-4">
                        <Button variant="outline" onClick={() => setDialogOpen(false)}>
                            Batal
                        </Button>
                        {dialogMode === 'bulk' ? (
                            <Button disabled={bulkLoading} onClick={storeBulk}>
                                {bulkLoading ? (
                                    <>
                                        <Loader2 className="mr-2 h-4 w-4 animate-spin" /> Menyimpan...
                                    </>
                                ) : (
                                    `Tambah ${selectedIds.size} Layanan`
                                )}
                            </Button>
                        ) : (
                            <Button disabled={storeLoading} onClick={storeService}>
                                {storeLoading ? (
                                    <>
                                        <Loader2 className="mr-2 h-4 w-4 animate-spin" /> Menyimpan...
                                    </>
                                ) : (
                                    'Simpan'
                                )}
                            </Button>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
