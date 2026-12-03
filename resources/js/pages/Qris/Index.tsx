import React, { useState } from 'react';
import { Head, router, useForm } from '@inertiajs/react';
import AuthenticatedLayout from '@/layouts/AuthenticatedLayout';
import {
    QrCode,
    LayoutDashboard,
    FileBadge,
    History,
    Landmark,
    Download,
    Printer,
    FileText,
    RefreshCw,
    CheckCircle2,
    Clock,
    AlertTriangle,
    ShieldCheck,
    Wallet,
    Lock,
    ArrowUpRight,
    Sparkles,
    Search,
    Building2,
} from 'lucide-react';
import {
    ResponsiveContainer,
    BarChart,
    Bar,
    XAxis,
    YAxis,
    Tooltip,
    CartesianGrid,
} from 'recharts';

interface StoreOption {
    id: string;
    name: string;
    code: string;
    address: string | null;
    phone: string | null;
}

interface QrisMerchant {
    id: string;
    store_id: string;
    merchant_name: string;
    merchant_city: string;
    postal_code: string | null;
    nmid: string;
    sub_merchant_id: string;
    gateway_provider: string;
    static_qris_payload: string;
    mdr_rate: string | number;
    owner_name: string;
    owner_nik: string;
    business_type: string;
    ktp_image_path: string | null;
    store_photo_path: string | null;
    bank_code: string | null;
    bank_name: string | null;
    bank_account_number: string | null;
    bank_account_holder: string | null;
    available_balance: string | number;
    pending_balance: string | number;
    total_settled: string | number;
    status: 'pending_verification' | 'active' | 'rejected' | 'suspended';
    rejection_reason: string | null;
    submitted_at: string | null;
    verified_at: string | null;
}

interface QrisTransactionItem {
    id: string;
    reference_id: string;
    qris_type: 'dynamic' | 'static';
    gross_amount: string | number;
    mdr_fee: string | number;
    net_amount: string | number;
    issuer_name: string | null;
    rrn: string | null;
    status: 'pending' | 'paid' | 'expired' | 'failed' | 'refunded';
    paid_at: string | null;
    created_at: string;
    order?: {
        id: string;
        order_number: string;
    } | null;
}

interface SettlementItem {
    id: string;
    settlement_number: string;
    amount: string | number;
    transfer_fee: string | number;
    net_disbursed: string | number;
    bank_code: string;
    bank_name: string;
    bank_account_number: string;
    bank_account_holder: string;
    status: 'pending' | 'processing' | 'completed' | 'failed';
    external_reference: string | null;
    processed_at: string | null;
    created_at: string;
    requester?: { id: string; name: string } | null;
}

interface Props {
    stores: StoreOption[];
    selectedStore: StoreOption | null;
    merchant: QrisMerchant | null;
    staticQrSvg: string | null;
    kpis: {
        today_omzet: number;
        today_count: number;
        available_balance: number;
        pending_balance: number;
        total_settled: number;
        total_transactions: number;
        total_mdr_fee: number;
    };
    trend7Days: Array<{
        date: string;
        gross_amount: number;
        net_amount: number;
        count: number;
    }>;
    issuerBreakdown: Array<{
        issuer: string;
        total_amount: number;
        count: number;
        percentage: number;
    }>;
    transactions: {
        data: QrisTransactionItem[];
        links: Array<{ url: string | null; label: string; active: boolean }>;
        current_page: number;
        last_page: number;
        total: number;
    };
    settlements: SettlementItem[];
    transferFee?: number;
    filters: {
        store_id: string | null;
        date_from: string | null;
        date_to: string | null;
        status: string;
        qris_type: string;
        search: string;
    };
    isMockDriver: boolean;
}

type TabKey = 'dashboard' | 'profile' | 'transactions' | 'settlements';

const STATUS_BADGE: Record<string, { label: string; classes: string }> = {
    active: { label: 'Aktif', classes: 'bg-emerald-500/20 text-emerald-300 border-emerald-500/40' },
    pending_verification: { label: 'Menunggu Verifikasi', classes: 'bg-amber-500/20 text-amber-300 border-amber-500/40' },
    rejected: { label: 'Ditolak', classes: 'bg-rose-500/20 text-rose-300 border-rose-500/40' },
    suspended: { label: 'Ditangguhkan', classes: 'bg-slate-600/40 text-slate-300 border-slate-500/40' },
    paid: { label: 'Lunas', classes: 'bg-emerald-500/20 text-emerald-300 border-emerald-500/40' },
    pending: { label: 'Menunggu', classes: 'bg-amber-500/20 text-amber-300 border-amber-500/40' },
    expired: { label: 'Kedaluwarsa', classes: 'bg-slate-600/40 text-slate-300 border-slate-500/40' },
    failed: { label: 'Gagal', classes: 'bg-rose-500/20 text-rose-300 border-rose-500/40' },
    completed: { label: 'Selesai', classes: 'bg-emerald-500/20 text-emerald-300 border-emerald-500/40' },
    processing: { label: 'Diproses', classes: 'bg-blue-500/20 text-blue-300 border-blue-500/40' },
};

const BANK_OPTIONS = [
    { code: 'BCA', name: 'Bank Central Asia (BCA)' },
    { code: 'MANDIRI', name: 'Bank Mandiri' },
    { code: 'BRI', name: 'Bank Rakyat Indonesia (BRI)' },
    { code: 'BNI', name: 'Bank Negara Indonesia (BNI)' },
    { code: 'BSI', name: 'Bank Syariah Indonesia (BSI)' },
    { code: 'CIMB', name: 'CIMB Niaga' },
    { code: 'PERMATA', name: 'Bank Permata' },
];

export default function QrisIndex({
    stores,
    selectedStore,
    merchant,
    staticQrSvg,
    kpis,
    trend7Days,
    issuerBreakdown,
    transactions,
    settlements,
    transferFee = 2500,
    filters,
    isMockDriver,
}: Props) {
    const [activeTab, setActiveTab] = useState<TabKey>(merchant ? 'dashboard' : 'profile');
    const [thermalSize, setThermalSize] = useState<'58mm' | '80mm'>('80mm');
    const [checkingTxId, setCheckingTxId] = useState<string | null>(null);

    // Filter state
    const [searchText, setSearchText] = useState(filters.search || '');
    const [dateFrom, setDateFrom] = useState(filters.date_from || '');
    const [dateTo, setDateTo] = useState(filters.date_to || '');
    const [statusFilter, setStatusFilter] = useState(filters.status || 'all');
    const [typeFilter, setTypeFilter] = useState(filters.qris_type || 'all');

    // Onboarding 1x form (pre-fills if rejected for resubmission)
    const onboardingForm = useForm({
        store_id: selectedStore?.id || '',
        merchant_name: merchant?.merchant_name || (selectedStore?.name || '').toUpperCase().slice(0, 25),
        merchant_city: merchant?.merchant_city || 'JAKARTA',
        postal_code: merchant?.postal_code || '10110',
        owner_name: merchant?.owner_name || '',
        owner_nik: merchant?.owner_nik || '',
        business_type: merchant?.business_type || 'usaha_kecil',
        ktp_image: null as File | null,
        store_photo: null as File | null,
        bank_code: merchant?.bank_code || 'BCA',
        bank_name: merchant?.bank_name || 'Bank Central Asia (BCA)',
        bank_account_number: merchant?.bank_account_number || '',
        bank_account_holder: merchant?.bank_account_holder || '',
    });

    // Bank update form
    const bankForm = useForm({
        store_id: selectedStore?.id || '',
        bank_code: merchant?.bank_code || 'BCA',
        bank_name: merchant?.bank_name || 'Bank Central Asia (BCA)',
        bank_account_number: merchant?.bank_account_number || '',
        bank_account_holder: merchant?.bank_account_holder || '',
    });

    // Withdrawal form
    const settlementForm = useForm({
        store_id: selectedStore?.id || '',
        amount: '',
        notes: '',
    });

    // Static sandbox simulator form
    const simStaticForm = useForm({
        store_id: selectedStore?.id || '',
        amount: '50000',
        issuer_name: 'GoPay',
    });

    const formatRp = (val: number | string) =>
        new Intl.NumberFormat('id-ID', {
            style: 'currency',
            currency: 'IDR',
            minimumFractionDigits: 0,
            maximumFractionDigits: 0,
        }).format(Number(val || 0));

    const handleStoreSwitch = (storeId: string) => {
        router.get('/qris', { store_id: storeId }, { preserveState: false });
    };

    const handleSubmitOnboarding = (e: React.FormEvent) => {
        e.preventDefault();
        onboardingForm.post('/qris/onboarding', {
            forceFormData: true,
            preserveScroll: true,
        });
    };

    const handleSandboxActivate = () => {
        if (!merchant) return;
        router.post(`/qris/${merchant.id}/sandbox-activate`, {}, { preserveScroll: true });
    };

    const handleUpdateBank = (e: React.FormEvent) => {
        e.preventDefault();
        bankForm.put('/qris/bank-account', { preserveScroll: true });
    };

    const handleRequestSettlement = (e: React.FormEvent) => {
        e.preventDefault();
        settlementForm.post('/qris/settlements', {
            preserveScroll: true,
            onSuccess: () => settlementForm.setData({ ...settlementForm.data, amount: '', notes: '' }),
        });
    };

    const handleFilterTransactions = (e: React.FormEvent) => {
        e.preventDefault();
        router.get(
            '/qris',
            {
                store_id: selectedStore?.id,
                search: searchText || undefined,
                date_from: dateFrom || undefined,
                date_to: dateTo || undefined,
                status: statusFilter,
                qris_type: typeFilter,
            },
            { preserveState: true, preserveScroll: true }
        );
    };

    const handleResetFilters = () => {
        setSearchText('');
        setDateFrom('');
        setDateTo('');
        setStatusFilter('all');
        setTypeFilter('all');
        router.get('/qris', { store_id: selectedStore?.id }, { preserveState: true });
    };

    const handleManualInquire = (txId: string) => {
        setCheckingTxId(txId);
        router.post(
            `/qris/transactions/${txId}/inquire`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setCheckingTxId(null),
            }
        );
    };

    const handleThermalPrint = () => {
        window.print();
    };

    const merchantStatusBadge = merchant ? STATUS_BADGE[merchant.status] || STATUS_BADGE.pending_verification : null;

    return (
        <AuthenticatedLayout>
            <Head title="Manajemen QRIS" />

            {/* Dedicated Thermal Print Styles: only prints the thermal QR card */}
            <style>{`
                @media print {
                    body * { visibility: hidden !important; }
                    #printable-static-qris-thermal,
                    #printable-static-qris-thermal * {
                        visibility: visible !important;
                    }
                    #printable-static-qris-thermal {
                        position: fixed !important;
                        left: 0 !important;
                        top: 0 !important;
                        width: ${thermalSize === '58mm' ? '58mm' : '80mm'} !important;
                        padding: 4mm !important;
                        background: #fff !important;
                        color: #000 !important;
                    }
                }
            `}</style>

            <div className="space-y-6">
                {/* Page Header */}
                <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-slate-800/80 border border-slate-700/70 rounded-2xl p-5">
                    <div className="flex items-start gap-4">
                        <div className="w-12 h-12 rounded-2xl bg-rose-500/20 border border-rose-500/30 flex items-center justify-center shrink-0">
                            <QrCode className="w-6 h-6 text-rose-400" />
                        </div>
                        <div>
                            <div className="flex flex-wrap items-center gap-2.5">
                                <h1 className="text-xl font-black text-white tracking-tight">
                                    Manajemen Pembayaran QRIS
                                </h1>
                                {merchantStatusBadge ? (
                                    <span className={`text-xs px-2.5 py-0.5 rounded-full border font-semibold ${merchantStatusBadge.classes}`}>
                                        {merchantStatusBadge.label}
                                    </span>
                                ) : (
                                    <span className="text-xs px-2.5 py-0.5 rounded-full border bg-slate-700 text-slate-300 border-slate-600 font-semibold">
                                        Belum Terdaftar
                                    </span>
                                )}
                                {merchant && (
                                    <span className="text-xs px-2.5 py-0.5 rounded-full bg-blue-500/20 text-blue-300 border border-blue-500/30 font-mono">
                                        MDR {Number(merchant.mdr_rate).toFixed(2)}%
                                    </span>
                                )}
                            </div>
                            <p className="text-sm text-slate-400 mt-1">
                                Sub-Merchant Aggregator QRIS Nasional (1 Toko = 1 QRIS) &bull; Kasir Dinamis, Cetak Mandiri & Settlement Bank
                            </p>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-3">
                        {stores.length > 0 && (
                            <div className="flex items-center gap-2">
                                <Building2 className="w-4 h-4 text-slate-400" />
                                <select
                                    value={selectedStore?.id || ''}
                                    onChange={(e) => handleStoreSwitch(e.target.value)}
                                    className="bg-slate-900 border border-slate-700 text-slate-100 text-sm rounded-xl px-3 py-2 focus:outline-none focus:border-blue-500"
                                >
                                    {stores.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.name} ({s.code})
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}

                        {isMockDriver && merchant?.status === 'pending_verification' && (
                            <button
                                type="button"
                                onClick={handleSandboxActivate}
                                className="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-bold flex items-center gap-1.5 shadow-lg shadow-emerald-600/20 transition-all"
                            >
                                <Sparkles className="w-3.5 h-3.5" />
                                <span>Aktivasi Instan (Sandbox)</span>
                            </button>
                        )}
                    </div>
                </div>

                {/* 4 Tab Navigation */}
                <div className="flex flex-wrap gap-2 border-b border-slate-700/70 pb-3">
                    <button
                        type="button"
                        onClick={() => setActiveTab('dashboard')}
                        className={`px-4 py-2 rounded-xl text-sm font-semibold flex items-center gap-2 transition-all ${
                            activeTab === 'dashboard'
                                ? 'bg-blue-600 text-white shadow-lg shadow-blue-600/20'
                                : 'bg-slate-800 text-slate-300 hover:bg-slate-700 border border-slate-700'
                        }`}
                    >
                        <LayoutDashboard className="w-4 h-4" />
                        <span>Dashboard QRIS</span>
                    </button>
                    <button
                        type="button"
                        onClick={() => setActiveTab('profile')}
                        className={`px-4 py-2 rounded-xl text-sm font-semibold flex items-center gap-2 transition-all ${
                            activeTab === 'profile'
                                ? 'bg-blue-600 text-white shadow-lg shadow-blue-600/20'
                                : 'bg-slate-800 text-slate-300 hover:bg-slate-700 border border-slate-700'
                        }`}
                    >
                        <FileBadge className="w-4 h-4" />
                        <span>Profil &amp; Cetak QRIS Toko</span>
                    </button>
                    <button
                        type="button"
                        onClick={() => setActiveTab('transactions')}
                        className={`px-4 py-2 rounded-xl text-sm font-semibold flex items-center gap-2 transition-all ${
                            activeTab === 'transactions'
                                ? 'bg-blue-600 text-white shadow-lg shadow-blue-600/20'
                                : 'bg-slate-800 text-slate-300 hover:bg-slate-700 border border-slate-700'
                        }`}
                    >
                        <History className="w-4 h-4" />
                        <span>Riwayat Transaksi QRIS</span>
                    </button>
                    <button
                        type="button"
                        onClick={() => setActiveTab('settlements')}
                        className={`px-4 py-2 rounded-xl text-sm font-semibold flex items-center gap-2 transition-all ${
                            activeTab === 'settlements'
                                ? 'bg-blue-600 text-white shadow-lg shadow-blue-600/20'
                                : 'bg-slate-800 text-slate-300 hover:bg-slate-700 border border-slate-700'
                        }`}
                    >
                        <Landmark className="w-4 h-4" />
                        <span>Pencairan Dana (Settlement)</span>
                    </button>
                </div>

                {/* TAB 1: DASHBOARD QRIS */}
                {activeTab === 'dashboard' && (
                    <div className="space-y-6">
                        {!merchant && (
                            <div className="bg-amber-500/10 border border-amber-500/30 rounded-2xl p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                                <div className="flex items-start gap-3">
                                    <AlertTriangle className="w-5 h-5 text-amber-400 shrink-0 mt-0.5" />
                                    <div>
                                        <h3 className="text-sm font-bold text-amber-200">
                                            Toko {selectedStore?.name} Belum Terdaftar di Jaringan QRIS
                                        </h3>
                                        <p className="text-xs text-amber-300/80 mt-0.5">
                                            Lakukan pengajuan 1x QRIS Sub-Merchant agar kasir dapat membuat QR Dinamis dan mencetak poster QRIS Statis toko.
                                        </p>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setActiveTab('profile')}
                                    className="px-4 py-2 bg-amber-500 hover:bg-amber-400 text-slate-950 font-bold text-xs rounded-xl shrink-0"
                                >
                                    Ajukan QRIS Sekarang
                                </button>
                            </div>
                        )}

                        {/* 4 KPI Cards */}
                        <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
                            <div className="bg-slate-800 border border-slate-700/70 rounded-2xl p-5">
                                <div className="flex items-center justify-between text-xs text-slate-400 font-semibold uppercase">
                                    <span>Omzet QRIS Hari Ini</span>
                                    <ArrowUpRight className="w-4 h-4 text-emerald-400" />
                                </div>
                                <div className="text-2xl font-black text-white mt-2 font-mono">
                                    {formatRp(kpis.today_omzet)}
                                </div>
                                <p className="text-xs text-slate-400 mt-1">
                                    {kpis.today_count} transaksi lunas hari ini
                                </p>
                            </div>

                            <div className="bg-slate-800 border border-emerald-500/30 rounded-2xl p-5">
                                <div className="flex items-center justify-between text-xs text-emerald-300 font-semibold uppercase">
                                    <span>Saldo Siap Cair</span>
                                    <Wallet className="w-4 h-4 text-emerald-400" />
                                </div>
                                <div className="text-2xl font-black text-emerald-400 mt-2 font-mono">
                                    {formatRp(kpis.available_balance)}
                                </div>
                                <p className="text-xs text-slate-400 mt-1">
                                    Saldo bersih setelah potongan MDR
                                </p>
                            </div>

                            <div className="bg-slate-800 border border-slate-700/70 rounded-2xl p-5">
                                <div className="flex items-center justify-between text-xs text-slate-400 font-semibold uppercase">
                                    <span>Dana Tertahan</span>
                                    <Clock className="w-4 h-4 text-amber-400" />
                                </div>
                                <div className="text-2xl font-black text-amber-300 mt-2 font-mono">
                                    {formatRp(kpis.pending_balance)}
                                </div>
                                <p className="text-xs text-slate-400 mt-1">
                                    Total dicairkan: {formatRp(kpis.total_settled)}
                                </p>
                            </div>

                            <div className="bg-slate-800 border border-slate-700/70 rounded-2xl p-5">
                                <div className="flex items-center justify-between text-xs text-slate-400 font-semibold uppercase">
                                    <span>Total Transaksi</span>
                                    <ShieldCheck className="w-4 h-4 text-blue-400" />
                                </div>
                                <div className="text-2xl font-black text-white mt-2 font-mono">
                                    {kpis.total_transactions.toLocaleString('id-ID')}
                                </div>
                                <p className="text-xs text-slate-400 mt-1">
                                    Akumulasi biaya MDR: {formatRp(kpis.total_mdr_fee)}
                                </p>
                            </div>
                        </div>

                        {/* Charts & Issuer Breakdown */}
                        <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                            <div className="lg:col-span-2 bg-slate-800 border border-slate-700/70 rounded-2xl p-5">
                                <div className="flex items-center justify-between mb-4">
                                    <div>
                                        <h2 className="text-sm font-bold text-white">Tren Transaksi QRIS 7 Hari Terakhir</h2>
                                        <p className="text-xs text-slate-400">Perbandingan omzet bruto vs saldo bersih setelah MDR</p>
                                    </div>
                                </div>
                                <div className="h-72">
                                    <ResponsiveContainer width="100%" height="100%">
                                        <BarChart data={trend7Days}>
                                            <CartesianGrid strokeDasharray="3 3" stroke="#334155" />
                                            <XAxis dataKey="date" stroke="#94a3b8" fontSize={12} />
                                            <YAxis stroke="#94a3b8" fontSize={11} />
                                            <Tooltip
                                                contentStyle={{
                                                    backgroundColor: '#0f172a',
                                                    borderColor: '#334155',
                                                    borderRadius: '12px',
                                                    color: '#f8fafc',
                                                }}
                                                formatter={(value: any) => formatRp(Number(value || 0))}
                                            />
                                            <Bar dataKey="gross_amount" name="Omzet Bruto" fill="#3b82f6" radius={[6, 6, 0, 0]} />
                                            <Bar dataKey="net_amount" name="Saldo Bersih" fill="#10b981" radius={[6, 6, 0, 0]} />
                                        </BarChart>
                                    </ResponsiveContainer>
                                </div>
                            </div>

                            <div className="bg-slate-800 border border-slate-700/70 rounded-2xl p-5">
                                <h2 className="text-sm font-bold text-white mb-1">Sumber Pembayaran (Issuer)</h2>
                                <p className="text-xs text-slate-400 mb-4">Distribusi GoPay, DANA, OVO, ShopeePay &amp; Mobile Banking</p>

                                {issuerBreakdown.length === 0 ? (
                                    <div className="py-12 text-center text-xs text-slate-500">
                                        Belum ada transaksi QRIS yang selesai.
                                    </div>
                                ) : (
                                    <div className="space-y-3">
                                        {issuerBreakdown.map((item) => (
                                            <div key={item.issuer} className="space-y-1.5">
                                                <div className="flex items-center justify-between text-xs">
                                                    <span className="font-semibold text-slate-200">{item.issuer}</span>
                                                    <span className="text-slate-400 font-mono">
                                                        {formatRp(item.total_amount)} ({item.percentage}%)
                                                    </span>
                                                </div>
                                                <div className="w-full h-2 bg-slate-900 rounded-full overflow-hidden">
                                                    <div
                                                        className="h-full bg-rose-500 rounded-full"
                                                        style={{ width: `${Math.min(100, item.percentage)}%` }}
                                                    />
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                )}

                {/* TAB 2: PROFIL & CETAK QRIS TOKO */}
                {activeTab === 'profile' && (
                    <div className="grid grid-cols-1 lg:grid-cols-12 gap-6">
                        <div className="lg:col-span-7 bg-slate-800 border border-slate-700/70 rounded-2xl p-6">
                            {(!merchant || merchant.status === 'rejected') ? (
                                <form onSubmit={handleSubmitOnboarding} className="space-y-4">
                                    {merchant?.status === 'rejected' && (
                                        <div className="p-3.5 rounded-xl bg-rose-500/10 border border-rose-500/40 text-xs text-rose-200 space-y-1">
                                            <div className="font-bold text-rose-300">Pengajuan QRIS Ditolak &mdash; Silakan Perbaiki &amp; Ajukan Ulang</div>
                                            {merchant.rejection_reason && (
                                                <div>Alasan: {merchant.rejection_reason}</div>
                                            )}
                                        </div>
                                    )}
                                    <div className="flex items-start justify-between border-b border-slate-700 pb-4">
                                        <div>
                                            <h2 className="text-base font-bold text-white">
                                                Pengajuan Sub-Merchant QRIS (1x Per Toko)
                                            </h2>
                                            <p className="text-xs text-slate-400 mt-1">
                                                Setiap cabang toko hanya dapat mendaftar 1 kali. Setelah diajukan, data terkunci read-only untuk kepatuhan KYC.
                                            </p>
                                        </div>
                                        <span className="text-[11px] px-2.5 py-1 rounded-lg bg-rose-500/20 text-rose-300 border border-rose-500/30 font-bold">
                                            1 Toko = 1 QRIS
                                        </span>
                                    </div>

                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <div>
                                            <label className="block text-xs font-semibold text-slate-300 mb-1">
                                                Nama Merchant QRIS (Maks. 25 Karakter)
                                            </label>
                                            <input
                                                type="text"
                                                maxLength={25}
                                                required
                                                value={onboardingForm.data.merchant_name}
                                                onChange={(e) => onboardingForm.setData('merchant_name', e.target.value.toUpperCase())}
                                                placeholder="WARUNG MAJU JAYA"
                                                className="w-full bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-sm text-white uppercase"
                                            />
                                            {onboardingForm.errors.merchant_name && (
                                                <p className="text-xs text-rose-400 mt-1">{onboardingForm.errors.merchant_name}</p>
                                            )}
                                        </div>

                                        <div>
                                            <label className="block text-xs font-semibold text-slate-300 mb-1">
                                                Kota Merchant (Maks. 15 Karakter)
                                            </label>
                                            <input
                                                type="text"
                                                maxLength={15}
                                                required
                                                value={onboardingForm.data.merchant_city}
                                                onChange={(e) => onboardingForm.setData('merchant_city', e.target.value.toUpperCase())}
                                                placeholder="JAKARTA"
                                                className="w-full bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-sm text-white uppercase"
                                            />
                                        </div>

                                        <div>
                                            <label className="block text-xs font-semibold text-slate-300 mb-1">
                                                Nama Pemilik / Penanggung Jawab (sesuai KTP)
                                            </label>
                                            <input
                                                type="text"
                                                required
                                                value={onboardingForm.data.owner_name}
                                                onChange={(e) => onboardingForm.setData('owner_name', e.target.value)}
                                                placeholder="Budi Santoso"
                                                className="w-full bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-sm text-white"
                                            />
                                        </div>

                                        <div>
                                            <label className="block text-xs font-semibold text-slate-300 mb-1">
                                                NIK KTP Pemilik
                                            </label>
                                            <input
                                                type="text"
                                                required
                                                value={onboardingForm.data.owner_nik}
                                                onChange={(e) => onboardingForm.setData('owner_nik', e.target.value)}
                                                placeholder="3171012345670001"
                                                className="w-full bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-sm text-white font-mono"
                                            />
                                            {onboardingForm.errors.owner_nik && (
                                                <p className="text-xs text-rose-400 mt-1">{onboardingForm.errors.owner_nik}</p>
                                            )}
                                        </div>

                                        <div>
                                            <label className="block text-xs font-semibold text-slate-300 mb-1">
                                                Skala Usaha (Klasifikasi MDR BI)
                                            </label>
                                            <select
                                                value={onboardingForm.data.business_type}
                                                onChange={(e) => onboardingForm.setData('business_type', e.target.value)}
                                                className="w-full bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-sm text-white"
                                            >
                                                <option value="usaha_mikro">Usaha Mikro (UMI)</option>
                                                <option value="usaha_kecil">Usaha Kecil (UKE)</option>
                                                <option value="usaha_menengah">Usaha Menengah (UME)</option>
                                                <option value="usaha_besar">Usaha Besar (UBE)</option>
                                            </select>
                                        </div>

                                        <div>
                                            <label className="block text-xs font-semibold text-slate-300 mb-1">
                                                Kode Pos Toko
                                            </label>
                                            <input
                                                type="text"
                                                maxLength={10}
                                                value={onboardingForm.data.postal_code}
                                                onChange={(e) => onboardingForm.setData('postal_code', e.target.value)}
                                                className="w-full bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-sm text-white font-mono"
                                            />
                                        </div>

                                        <div>
                                            <label className="block text-xs font-semibold text-slate-300 mb-1">
                                                Foto KTP Pemilik (Opsional di Sandbox)
                                            </label>
                                            <input
                                                type="file"
                                                accept="image/*"
                                                onChange={(e) => onboardingForm.setData('ktp_image', e.target.files?.[0] || null)}
                                                className="w-full bg-slate-900 border border-slate-700 rounded-xl px-3 py-1.5 text-xs text-slate-300"
                                            />
                                        </div>

                                        <div>
                                            <label className="block text-xs font-semibold text-slate-300 mb-1">
                                                Foto Tampak Depan Toko (Opsional)
                                            </label>
                                            <input
                                                type="file"
                                                accept="image/*"
                                                onChange={(e) => onboardingForm.setData('store_photo', e.target.files?.[0] || null)}
                                                className="w-full bg-slate-900 border border-slate-700 rounded-xl px-3 py-1.5 text-xs text-slate-300"
                                            />
                                        </div>
                                    </div>

                                    <div className="pt-2 border-t border-slate-700/70">
                                        <h3 className="text-xs font-bold text-slate-300 uppercase tracking-wider mb-3">
                                            Rekening Pencairan Awal
                                        </h3>
                                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                            <select
                                                value={onboardingForm.data.bank_code}
                                                onChange={(e) => {
                                                    const bank = BANK_OPTIONS.find((b) => b.code === e.target.value);
                                                    onboardingForm.setData({
                                                        ...onboardingForm.data,
                                                        bank_code: e.target.value,
                                                        bank_name: bank?.name || e.target.value,
                                                    });
                                                }}
                                                className="bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-sm text-white"
                                            >
                                                {BANK_OPTIONS.map((b) => (
                                                    <option key={b.code} value={b.code}>
                                                        {b.name}
                                                    </option>
                                                ))}
                                            </select>
                                            <input
                                                type="text"
                                                placeholder="Nomor Rekening"
                                                value={onboardingForm.data.bank_account_number}
                                                onChange={(e) => onboardingForm.setData('bank_account_number', e.target.value)}
                                                className="bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-sm text-white font-mono"
                                            />
                                            <input
                                                type="text"
                                                placeholder="Nama Pemilik Rekening"
                                                value={onboardingForm.data.bank_account_holder}
                                                onChange={(e) => onboardingForm.setData('bank_account_holder', e.target.value)}
                                                className="bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-sm text-white"
                                            />
                                        </div>
                                    </div>

                                    <div className="pt-3 flex justify-end">
                                        <button
                                            type="submit"
                                            disabled={onboardingForm.processing}
                                            className="px-6 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-500 disabled:opacity-50 text-white text-sm font-bold shadow-lg shadow-rose-600/20"
                                        >
                                            {onboardingForm.processing ? 'Mengirim Pengajuan...' : 'Ajukan QRIS Toko (1x Permanen)'}
                                        </button>
                                    </div>
                                </form>
                            ) : (
                                <div className="space-y-5">
                                    <div className="flex items-center justify-between border-b border-slate-700 pb-4">
                                        <div className="flex items-center gap-2.5">
                                            <Lock className="w-4 h-4 text-emerald-400" />
                                            <div>
                                                <h2 className="text-base font-bold text-white">
                                                    Profil Merchant QRIS (Terkunci Read-Only)
                                                </h2>
                                                <p className="text-xs text-slate-400">
                                                    Terdaftar di Master Aggregator sebagai Sub-Merchant: <span className="font-mono text-slate-200">{merchant.sub_merchant_id}</span>
                                                </p>
                                            </div>
                                        </div>
                                        <span className={`text-xs px-2.5 py-1 rounded-full border font-semibold ${merchantStatusBadge?.classes}`}>
                                            {merchantStatusBadge?.label}
                                        </span>
                                    </div>

                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                                        <div className="p-3 bg-slate-900/70 border border-slate-700/70 rounded-xl">
                                            <span className="text-[11px] text-slate-400 uppercase block">Nama Merchant QRIS</span>
                                            <span className="font-bold text-white">{merchant.merchant_name}</span>
                                        </div>
                                        <div className="p-3 bg-slate-900/70 border border-slate-700/70 rounded-xl">
                                            <span className="text-[11px] text-slate-400 uppercase block">NMID Nasional</span>
                                            <span className="font-bold font-mono text-blue-300">{merchant.nmid}</span>
                                        </div>
                                        <div className="p-3 bg-slate-900/70 border border-slate-700/70 rounded-xl">
                                            <span className="text-[11px] text-slate-400 uppercase block">Kota &amp; Kode Pos</span>
                                            <span className="font-medium text-slate-200">{merchant.merchant_city} ({merchant.postal_code})</span>
                                        </div>
                                        <div className="p-3 bg-slate-900/70 border border-slate-700/70 rounded-xl">
                                            <span className="text-[11px] text-slate-400 uppercase block">Pemilik KYC / NIK</span>
                                            <span className="font-medium text-slate-200">{merchant.owner_name} ({merchant.owner_nik})</span>
                                        </div>
                                        <div className="p-3 bg-slate-900/70 border border-slate-700/70 rounded-xl">
                                            <span className="text-[11px] text-slate-400 uppercase block">Skala Usaha &amp; MDR</span>
                                            <span className="font-medium text-slate-200 uppercase">
                                                {merchant.business_type.replace('_', ' ')} &bull; {Number(merchant.mdr_rate).toFixed(2)}%
                                            </span>
                                        </div>
                                        <div className="p-3 bg-slate-900/70 border border-slate-700/70 rounded-xl">
                                            <span className="text-[11px] text-slate-400 uppercase block">Gateway Provider</span>
                                            <span className="font-mono text-slate-200 uppercase">{merchant.gateway_provider}</span>
                                        </div>
                                        {(merchant.ktp_image_path || merchant.store_photo_path) && (
                                            <div className="sm:col-span-2 p-3 bg-slate-900/70 border border-slate-700/70 rounded-xl flex flex-wrap items-center gap-4">
                                                <span className="text-[11px] text-slate-400 uppercase">Dokumen KYC Terlampir:</span>
                                                {merchant.ktp_image_path && (
                                                    <a
                                                        href={`/storage/${merchant.ktp_image_path}`}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        className="text-xs text-blue-400 hover:text-blue-300 underline font-semibold"
                                                    >
                                                        Lihat Foto KTP
                                                    </a>
                                                )}
                                                {merchant.store_photo_path && (
                                                    <a
                                                        href={`/storage/${merchant.store_photo_path}`}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        className="text-xs text-emerald-400 hover:text-emerald-300 underline font-semibold"
                                                    >
                                                        Lihat Foto Toko
                                                    </a>
                                                )}
                                            </div>
                                        )}
                                    </div>

                                    {isMockDriver && merchant.status === 'active' && (
                                        <form
                                            onSubmit={(e) => {
                                                e.preventDefault();
                                                simStaticForm.post('/qris/simulate-static', { preserveScroll: true });
                                            }}
                                            className="p-4 rounded-xl bg-indigo-500/10 border border-indigo-500/30 space-y-3"
                                        >
                                            <div className="flex items-center gap-2 text-xs font-bold text-indigo-300">
                                                <Sparkles className="w-4 h-4" />
                                                <span>Simulasi Pembayaran QRIS Statis (Meja / Kasir Sandbox)</span>
                                            </div>
                                            <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                                <input
                                                    type="number"
                                                    min={1000}
                                                    value={simStaticForm.data.amount}
                                                    onChange={(e) => simStaticForm.setData('amount', e.target.value)}
                                                    className="bg-slate-900 border border-slate-700 rounded-lg px-3 py-1.5 text-sm text-white font-mono"
                                                    placeholder="Nominal"
                                                />
                                                <select
                                                    value={simStaticForm.data.issuer_name}
                                                    onChange={(e) => simStaticForm.setData('issuer_name', e.target.value)}
                                                    className="bg-slate-900 border border-slate-700 rounded-lg px-3 py-1.5 text-sm text-white"
                                                >
                                                    <option value="GoPay">GoPay</option>
                                                    <option value="DANA">DANA</option>
                                                    <option value="OVO">OVO</option>
                                                    <option value="ShopeePay">ShopeePay</option>
                                                    <option value="BCA Mobile">BCA Mobile</option>
                                                </select>
                                                <button
                                                    type="submit"
                                                    disabled={simStaticForm.processing}
                                                    className="px-3 py-1.5 rounded-lg bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-bold"
                                                >
                                                    Simulasikan Masuk
                                                </button>
                                            </div>
                                        </form>
                                    )}
                                </div>
                            )}
                        </div>

                        {/* Live Preview Kartu QRIS & Download / Thermal Actions */}
                        <div className="lg:col-span-5 space-y-4">
                            <div className="bg-slate-800 border border-slate-700/70 rounded-2xl p-6">
                                <h3 className="text-sm font-bold text-white mb-4 flex items-center justify-between">
                                    <span>Live Preview Kartu QRIS Resmi</span>
                                    <select
                                        value={thermalSize}
                                        onChange={(e) => setThermalSize(e.target.value as '58mm' | '80mm')}
                                        className="bg-slate-900 border border-slate-700 text-xs text-slate-200 rounded-lg px-2 py-1"
                                    >
                                        <option value="80mm">Thermal 80mm</option>
                                        <option value="58mm">Thermal 58mm</option>
                                    </select>
                                </h3>

                                {merchant && staticQrSvg ? (
                                    <>
                                        <div
                                            id="printable-static-qris-thermal"
                                            className="bg-white text-slate-900 rounded-2xl border-2 border-slate-300 overflow-hidden max-w-xs mx-auto shadow-xl"
                                        >
                                            <div className="bg-red-600 text-white px-4 py-3 text-center">
                                                <div className="text-2xl font-black tracking-widest leading-none">QRIS</div>
                                                <div className="text-[9px] tracking-wider uppercase mt-1 opacity-90">
                                                    QR Code Standar Pembayaran Nasional
                                                </div>
                                            </div>
                                            <div className="p-4 text-center space-y-2">
                                                <div className="font-black text-base uppercase text-slate-900">
                                                    {merchant.merchant_name}
                                                </div>
                                                <div className="inline-block px-2.5 py-0.5 rounded bg-slate-100 border border-slate-300 text-[11px] font-mono font-bold text-slate-700">
                                                    NMID: {merchant.nmid}
                                                </div>
                                                <div
                                                    className="mx-auto w-52 h-52 p-2 bg-white border border-slate-200 rounded-xl flex items-center justify-center [&>svg]:w-full [&>svg]:h-full"
                                                    dangerouslySetInnerHTML={{ __html: staticQrSvg }}
                                                />
                                                <div className="text-[11px] font-bold text-red-600 uppercase">
                                                    Satu QRIS Untuk Semua Pembayaran
                                                </div>
                                                <div className="text-[9px] text-slate-500">
                                                    GoPay &bull; OVO &bull; DANA &bull; ShopeePay &bull; LinkAja &bull; Mobile Banking
                                                </div>
                                            </div>
                                        </div>

                                        {merchant.status === 'active' ? (
                                            <div className="grid grid-cols-3 gap-2 mt-5">
                                                <a
                                                    href={`/qris/download/png?store_id=${selectedStore?.id}`}
                                                    className="py-2.5 px-3 rounded-xl bg-slate-700 hover:bg-slate-600 text-white text-xs font-bold flex items-center justify-center gap-1.5 transition-colors"
                                                >
                                                    <Download className="w-3.5 h-3.5 text-blue-400" />
                                                    <span>Download PNG</span>
                                                </a>
                                                <a
                                                    href={`/qris/download/pdf?store_id=${selectedStore?.id}`}
                                                    className="py-2.5 px-3 rounded-xl bg-rose-600 hover:bg-rose-500 text-white text-xs font-bold flex items-center justify-center gap-1.5 transition-colors"
                                                >
                                                    <FileText className="w-3.5 h-3.5" />
                                                    <span>PDF (A5)</span>
                                                </a>
                                                <button
                                                    type="button"
                                                    onClick={handleThermalPrint}
                                                    className="py-2.5 px-3 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-bold flex items-center justify-center gap-1.5 transition-colors"
                                                >
                                                    <Printer className="w-3.5 h-3.5" />
                                                    <span>Print Thermal</span>
                                                </button>
                                            </div>
                                        ) : (
                                            <div className="mt-4 p-3 rounded-xl bg-amber-500/10 border border-amber-500/30 text-xs text-amber-200 text-center">
                                                Unduh PNG, Poster PDF A5, dan Print Thermal aktif setelah pengajuan QRIS diverifikasi (status Aktif).
                                            </div>
                                        )}
                                    </>
                                ) : (
                                    <div className="py-16 text-center text-xs text-slate-500 border border-dashed border-slate-700 rounded-xl">
                                        Ajukan QRIS toko terlebih dahulu untuk melihat pratinjau kartu &amp; mengunduh PNG/PDF A5/Thermal.
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                )}

                {/* TAB 3: RIWAYAT TRANSAKSI QRIS */}
                {activeTab === 'transactions' && (
                    <div className="bg-slate-800 border border-slate-700/70 rounded-2xl p-5 space-y-4">
                        <form onSubmit={handleFilterTransactions} className="grid grid-cols-1 md:grid-cols-6 gap-3">
                            <div className="md:col-span-2 relative">
                                <Search className="w-4 h-4 text-slate-400 absolute left-3 top-2.5" />
                                <input
                                    type="text"
                                    value={searchText}
                                    onChange={(e) => setSearchText(e.target.value)}
                                    placeholder="Cari Reference ID, RRN, Issuer..."
                                    className="w-full bg-slate-900 border border-slate-700 rounded-xl pl-9 pr-3 py-2 text-xs text-white"
                                />
                            </div>
                            <input
                                type="date"
                                value={dateFrom}
                                onChange={(e) => setDateFrom(e.target.value)}
                                className="bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-xs text-white"
                            />
                            <input
                                type="date"
                                value={dateTo}
                                onChange={(e) => setDateTo(e.target.value)}
                                className="bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-xs text-white"
                            />
                            <select
                                value={statusFilter}
                                onChange={(e) => setStatusFilter(e.target.value)}
                                className="bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-xs text-white"
                            >
                                <option value="all">Semua Status</option>
                                <option value="paid">Lunas (Paid)</option>
                                <option value="pending">Menunggu (Pending)</option>
                                <option value="expired">Kedaluwarsa</option>
                                <option value="failed">Gagal</option>
                            </select>
                            <div className="flex gap-2">
                                <button
                                    type="submit"
                                    className="flex-1 px-3 py-2 bg-blue-600 hover:bg-blue-500 text-white text-xs font-bold rounded-xl"
                                >
                                    Filter
                                </button>
                                <button
                                    type="button"
                                    onClick={handleResetFilters}
                                    className="px-3 py-2 bg-slate-700 hover:bg-slate-600 text-slate-200 text-xs font-semibold rounded-xl"
                                >
                                    Reset
                                </button>
                            </div>
                        </form>

                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="bg-slate-900/70 text-slate-400 uppercase border-b border-slate-700">
                                    <tr>
                                        <th className="py-3 px-3">Waktu</th>
                                        <th className="py-3 px-3">Ref ID / Invoice POS</th>
                                        <th className="py-3 px-3">Tipe</th>
                                        <th className="py-3 px-3">Issuer</th>
                                        <th className="py-3 px-3 text-right">Bruto</th>
                                        <th className="py-3 px-3 text-right">Potongan MDR</th>
                                        <th className="py-3 px-3 text-right">Saldo Bersih</th>
                                        <th className="py-3 px-3">Status</th>
                                        <th className="py-3 px-3 text-right">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-700/60">
                                    {transactions.data.length === 0 ? (
                                        <tr>
                                            <td colSpan={9} className="py-10 text-center text-slate-500">
                                                Belum ada riwayat transaksi QRIS untuk filter ini.
                                            </td>
                                        </tr>
                                    ) : (
                                        transactions.data.map((tx) => {
                                            const badge = STATUS_BADGE[tx.status] || STATUS_BADGE.pending;
                                            return (
                                                <tr key={tx.id} className="hover:bg-slate-700/30">
                                                    <td className="py-3 px-3 text-slate-300 whitespace-nowrap">
                                                        {new Date(tx.paid_at || tx.created_at).toLocaleString('id-ID')}
                                                    </td>
                                                    <td className="py-3 px-3">
                                                        <div className="font-mono font-semibold text-white">{tx.reference_id}</div>
                                                        {tx.order?.order_number && (
                                                            <div className="text-[11px] text-blue-400 font-mono">
                                                                POS: {tx.order.order_number}
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="py-3 px-3 uppercase font-semibold text-slate-300">
                                                        {tx.qris_type === 'dynamic' ? 'Dinamis Kasir' : 'Statis Meja'}
                                                    </td>
                                                    <td className="py-3 px-3 text-slate-200">
                                                        {tx.issuer_name || '-'}
                                                    </td>
                                                    <td className="py-3 px-3 text-right font-mono text-white">
                                                        {formatRp(tx.gross_amount)}
                                                    </td>
                                                    <td className="py-3 px-3 text-right font-mono text-rose-400">
                                                        -{formatRp(tx.mdr_fee)}
                                                    </td>
                                                    <td className="py-3 px-3 text-right font-mono font-bold text-emerald-400">
                                                        {formatRp(tx.net_amount)}
                                                    </td>
                                                    <td className="py-3 px-3">
                                                        <span className={`px-2 py-0.5 rounded-full border text-[11px] font-semibold ${badge.classes}`}>
                                                            {badge.label}
                                                        </span>
                                                    </td>
                                                    <td className="py-3 px-3 text-right">
                                                        <button
                                                            type="button"
                                                            onClick={() => handleManualInquire(tx.id)}
                                                            disabled={checkingTxId === tx.id}
                                                            className="px-2.5 py-1 rounded-lg bg-slate-700 hover:bg-slate-600 text-slate-200 text-[11px] font-semibold inline-flex items-center gap-1"
                                                        >
                                                            <RefreshCw className={`w-3 h-3 ${checkingTxId === tx.id ? 'animate-spin' : ''}`} />
                                                            <span>Cek Status</span>
                                                        </button>
                                                    </td>
                                                </tr>
                                            );
                                        })
                                    )}
                                </tbody>
                            </table>
                        </div>

                        {transactions.total > transactions.data.length && (
                            <div className="pt-4 border-t border-slate-700 flex items-center justify-between text-xs text-slate-400">
                                <span>Menampilkan {transactions.data.length} dari {transactions.total} transaksi</span>
                                <div className="flex gap-1">
                                    {transactions.links.map((link, idx) => (
                                        <button
                                            key={idx}
                                            type="button"
                                            disabled={!link.url}
                                            onClick={() => link.url && router.get(link.url, {}, { preserveState: true })}
                                            dangerouslySetInnerHTML={{ __html: link.label }}
                                            className={`px-3 py-1 rounded-md ${
                                                link.active
                                                    ? 'bg-blue-600 text-white font-bold'
                                                    : 'bg-slate-900 text-slate-300 hover:bg-slate-700'
                                            } ${!link.url ? 'opacity-40 cursor-not-allowed' : ''}`}
                                        />
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>
                )}

                {/* TAB 4: PENCAIRAN DANA (SETTLEMENT) */}
                {activeTab === 'settlements' && (
                    <div className="space-y-6">
                        {!merchant ? (
                            <div className="bg-slate-800 border border-slate-700 rounded-2xl p-8 text-center text-sm text-slate-400">
                                Silakan daftarkan QRIS Toko terlebih dahulu pada tab Profil &amp; Cetak QRIS Toko.
                            </div>
                        ) : (
                            <>
                                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                                    {/* Bank Destination Form */}
                                    <form onSubmit={handleUpdateBank} className="bg-slate-800 border border-slate-700/70 rounded-2xl p-5 space-y-4">
                                        <div className="flex items-center gap-2 border-b border-slate-700 pb-3">
                                            <Landmark className="w-4 h-4 text-blue-400" />
                                            <h3 className="text-sm font-bold text-white">Rekening Bank Tujuan Pencairan</h3>
                                        </div>

                                        <div className="space-y-3">
                                            <div>
                                                <label className="block text-xs font-semibold text-slate-300 mb-1">Bank</label>
                                                <select
                                                    value={bankForm.data.bank_code}
                                                    onChange={(e) => {
                                                        const bank = BANK_OPTIONS.find((b) => b.code === e.target.value);
                                                        bankForm.setData({
                                                            ...bankForm.data,
                                                            bank_code: e.target.value,
                                                            bank_name: bank?.name || e.target.value,
                                                        });
                                                    }}
                                                    className="w-full bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-sm text-white"
                                                >
                                                    {BANK_OPTIONS.map((b) => (
                                                        <option key={b.code} value={b.code}>
                                                            {b.name}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                            <div>
                                                <label className="block text-xs font-semibold text-slate-300 mb-1">Nomor Rekening</label>
                                                <input
                                                    type="text"
                                                    required
                                                    value={bankForm.data.bank_account_number}
                                                    onChange={(e) => bankForm.setData('bank_account_number', e.target.value)}
                                                    className="w-full bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-sm text-white font-mono"
                                                />
                                            </div>
                                            <div>
                                                <label className="block text-xs font-semibold text-slate-300 mb-1">Atas Nama Rekening</label>
                                                <input
                                                    type="text"
                                                    required
                                                    value={bankForm.data.bank_account_holder}
                                                    onChange={(e) => bankForm.setData('bank_account_holder', e.target.value)}
                                                    className="w-full bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-sm text-white"
                                                />
                                            </div>
                                        </div>

                                        <div className="flex justify-end">
                                            <button
                                                type="submit"
                                                disabled={bankForm.processing}
                                                className="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-bold"
                                            >
                                                {bankForm.processing ? 'Menyimpan...' : 'Simpan Rekening Bank'}
                                            </button>
                                        </div>
                                    </form>

                                    {/* Settlement Withdrawal Form */}
                                    <form onSubmit={handleRequestSettlement} className="bg-slate-800 border border-slate-700/70 rounded-2xl p-5 space-y-4">
                                        <div className="flex items-center justify-between border-b border-slate-700 pb-3">
                                            <div className="flex items-center gap-2">
                                                <Wallet className="w-4 h-4 text-emerald-400" />
                                                <h3 className="text-sm font-bold text-white">Tarik Saldo QRIS ke Rekening</h3>
                                            </div>
                                            <span className="text-xs font-mono font-bold text-emerald-400">
                                                Siap Cair: {formatRp(kpis.available_balance)}
                                            </span>
                                        </div>

                                        <div className="space-y-3">
                                            <div>
                                                <div className="flex items-center justify-between mb-1">
                                                    <label className="text-xs font-semibold text-slate-300">
                                                        Nominal Penarikan (Min. Rp 10.000)
                                                    </label>
                                                    <button
                                                        type="button"
                                                        onClick={() => settlementForm.setData('amount', String(Math.floor(kpis.available_balance)))}
                                                        className="text-[11px] text-blue-400 hover:text-blue-300 font-semibold"
                                                    >
                                                        Tarik Semua
                                                    </button>
                                                </div>
                                                <input
                                                    type="number"
                                                    min={10000}
                                                    required
                                                    value={settlementForm.data.amount}
                                                    onChange={(e) => settlementForm.setData('amount', e.target.value)}
                                                    placeholder="Contoh: 500000"
                                                    className="w-full bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-sm text-white font-mono"
                                                />
                                            </div>
                                            <div>
                                                <label className="block text-xs font-semibold text-slate-300 mb-1">Catatan (Opsional)</label>
                                                <input
                                                    type="text"
                                                    value={settlementForm.data.notes}
                                                    onChange={(e) => settlementForm.setData('notes', e.target.value)}
                                                    placeholder="Penarikan omzet harian QRIS"
                                                    className="w-full bg-slate-900 border border-slate-700 rounded-xl px-3 py-2 text-sm text-white"
                                                />
                                            </div>
                                            <div className="p-3 rounded-xl bg-slate-900/60 border border-slate-700 text-xs text-slate-400 flex items-center justify-between">
                                                <span>Biaya Transfer Kliring / BI-FAST</span>
                                                <span className="font-mono text-slate-200">{formatRp(transferFee)}</span>
                                            </div>
                                        </div>

                                        <div className="flex justify-end">
                                            <button
                                                type="submit"
                                                disabled={settlementForm.processing || kpis.available_balance < 10000}
                                                className="px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 disabled:opacity-40 text-white text-xs font-bold flex items-center gap-1.5"
                                            >
                                                <CheckCircle2 className="w-4 h-4" />
                                                <span>{settlementForm.processing ? 'Memproses...' : 'Ajukan Pencairan Dana'}</span>
                                            </button>
                                        </div>
                                    </form>
                                </div>

                                {/* Settlement History Table */}
                                <div className="bg-slate-800 border border-slate-700/70 rounded-2xl p-5">
                                    <h3 className="text-sm font-bold text-white mb-4">Riwayat Pencairan Dana (Settlement)</h3>
                                    <div className="overflow-x-auto">
                                        <table className="w-full text-left text-xs">
                                            <thead className="bg-slate-900/70 text-slate-400 uppercase border-b border-slate-700">
                                                <tr>
                                                    <th className="py-3 px-3">No. Settlement</th>
                                                    <th className="py-3 px-3">Tanggal</th>
                                                    <th className="py-3 px-3">Bank Tujuan</th>
                                                    <th className="py-3 px-3 text-right">Penarikan</th>
                                                    <th className="py-3 px-3 text-right">Biaya Admin</th>
                                                    <th className="py-3 px-3 text-right">Dana Diterima</th>
                                                    <th className="py-3 px-3">Status</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-slate-700/60">
                                                {settlements.length === 0 ? (
                                                    <tr>
                                                        <td colSpan={7} className="py-8 text-center text-slate-500">
                                                            Belum ada riwayat penarikan dana QRIS.
                                                        </td>
                                                    </tr>
                                                ) : (
                                                    settlements.map((stl) => {
                                                        const badge = STATUS_BADGE[stl.status] || STATUS_BADGE.processing;
                                                        return (
                                                            <tr key={stl.id} className="hover:bg-slate-700/30">
                                                                <td className="py-3 px-3 font-mono font-bold text-white">
                                                                    {stl.settlement_number}
                                                                    {stl.external_reference && (
                                                                        <div className="text-[10px] text-slate-400">Ref: {stl.external_reference}</div>
                                                                    )}
                                                                </td>
                                                                <td className="py-3 px-3 text-slate-300">
                                                                    {new Date(stl.processed_at || stl.created_at).toLocaleString('id-ID')}
                                                                </td>
                                                                <td className="py-3 px-3">
                                                                    <div className="text-white font-semibold">{stl.bank_code} - {stl.bank_account_number}</div>
                                                                    <div className="text-[11px] text-slate-400">a.n {stl.bank_account_holder}</div>
                                                                </td>
                                                                <td className="py-3 px-3 text-right font-mono text-white">
                                                                    {formatRp(stl.amount)}
                                                                </td>
                                                                <td className="py-3 px-3 text-right font-mono text-rose-400">
                                                                    -{formatRp(stl.transfer_fee)}
                                                                </td>
                                                                <td className="py-3 px-3 text-right font-mono font-bold text-emerald-400">
                                                                    {formatRp(stl.net_disbursed)}
                                                                </td>
                                                                <td className="py-3 px-3">
                                                                    <span className={`px-2 py-0.5 rounded-full border text-[11px] font-semibold ${badge.classes}`}>
                                                                        {badge.label}
                                                                    </span>
                                                                </td>
                                                            </tr>
                                                        );
                                                    })
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </>
                        )}
                    </div>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
