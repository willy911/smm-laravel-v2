import { formatAmount } from '@/lib/utils';

/**
 * Memetakan nilai mentah 0/1 pada log update layanan menjadi label yang terbaca manusia.
 *
 * Log lama di database tetap menyimpan angka 0/1 (mis. `{ from: 1, to: 0 }`) tanpa field `type`
 * untuk perubahan status dukungan (refill/cancel). Pemetaan dilakukan saat render — bukan
 * migrasi data — supaya log lama maupun log baru sama-sama terbaca, dan bahasanya otomatis
 * mengikuti locale pembaca.
 *
 * @param {*} value Nilai mentah dari `content_params`.
 * @param {(key: string) => string} t Fungsi terjemahan i18next.
 * @returns {string} Label "didukung" atau "tidak didukung" sesuai locale aktif.
 */
function mapSupportValue(value, t) {
    const isSupported = value === true || Number(value) === 1;
    return isSupported ? t('services:updates.labels.supported') : t('services:updates.labels.not-supported');
}

/**
 * Memformat `content_params` log update layanan agar terbaca manusia tanpa memutasi objek asli.
 *
 * @param {string} contentKey Key terjemahan log (mis. `services:updates.description.cancel-support-updated`).
 * @param {object} params Nilai `content_params` dari API.
 * @param {(key: string) => string} t Fungsi terjemahan i18next.
 * @param {(amount: number) => string} [formatCurrency] Formatter mata uang per-komponen.
 * @returns {object} Salinan params yang sudah diformat.
 */
export function formatServiceUpdateParams(contentKey, params, t, formatCurrency) {
    if (!params) return params;

    const formattedParams = { ...params };

    if (params.type === 'amount') {
        if (params.from !== undefined) formattedParams.from = formatAmount(params.from);
        if (params.to !== undefined) formattedParams.to = formatAmount(params.to);
    } else if (params.type === 'currency') {
        if (typeof formatCurrency === 'function') {
            if (params.from !== undefined) formattedParams.from = formatCurrency(params.from);
            if (params.to !== undefined) formattedParams.to = formatCurrency(params.to);
        }
    }

    if (typeof contentKey === 'string' && contentKey.includes('support-updated')) {
        if (params.from !== undefined) formattedParams.from = mapSupportValue(params.from, t);
        if (params.to !== undefined) formattedParams.to = mapSupportValue(params.to, t);
    }

    return formattedParams;
}
