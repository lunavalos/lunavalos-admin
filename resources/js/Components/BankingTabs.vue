<script setup>
import { Link } from '@inertiajs/vue3';

const tabs = [
    { route: 'banking.reconcile',      label: 'Conciliación' },
    { route: 'banking.receivables',    label: 'Por cobrar' },
    { route: 'banking.received.index', label: 'Facturas recibidas' },
    { route: 'banking.index',          label: 'Estados de cuenta y emisores' },
];
</script>

<template>
    <nav class="flex flex-wrap gap-1">
        <Link v-for="t in tabs" :key="t.route" :href="route(t.route)"
            :class="['px-3 py-1.5 rounded text-sm', route().current(t.route) ? 'bg-[#264ab3] text-white' : 'text-gray-600 hover:bg-gray-100']">
            {{ t.label }}
        </Link>
    </nav>
</template>
