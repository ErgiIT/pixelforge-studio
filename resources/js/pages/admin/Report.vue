<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { type Money } from '@/lib/money';
import { type BreadcrumbItem } from '@/types';
import { Head, router, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';

interface DayRow {
    date?: string;
    generations: number;
    charged: Money;
    provider_cost: Money;
    profit: Money;
    pixelforge_generations: number | null;
    pixelforge_cost: Money | null;
    matches: boolean | null;
}

interface UserDayRow {
    date: string;
    user: string;
    generations: number;
    charged: Money;
    provider_cost: Money;
    profit: Money;
}

const props = defineProps<{
    startDate: string;
    endDate: string;
    usageError: string | null;
    days: DayRow[];
    totals: DayRow;
    userDays: UserDayRow[];
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Admin report', href: '/admin/report' }];

const start = ref(props.startDate);
const end = ref(props.endDate);
const errors = usePage().props.errors as Record<string, string>;

// Like a GET form in Blade: the dates go in the query string and the controller rebuilds the report.
function applyRange() {
    router.get(route('admin.report'), { start_date: start.value, end_date: end.value }, { preserveScroll: true });
}
</script>

<template>
    <Head title="Admin report" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="space-y-6 p-4">
            <form class="flex flex-wrap items-end gap-3" @submit.prevent="applyRange">
                <div class="grid gap-1">
                    <Label for="start">From (UTC)</Label>
                    <Input id="start" v-model="start" type="date" class="w-44" />
                </div>
                <div class="grid gap-1">
                    <Label for="end">To (UTC)</Label>
                    <Input id="end" v-model="end" type="date" class="w-44" />
                </div>
                <Button type="submit">Show</Button>
                <InputError :message="errors.start_date ?? errors.end_date" class="w-full" />
            </form>

            <p class="text-sm text-muted-foreground">
                Days are UTC and grouped by when each generation <strong>completed</strong>, the same way Pixelforge bills. Pixelforge reports usage
                per API key, so its column only matches for the key this environment uses. A ✗ on today can mean a result is still on its way.
            </p>
            <p v-if="usageError" class="text-sm text-amber-700 dark:text-amber-400">{{ usageError }}</p>

            <section>
                <h2 class="mb-2 font-semibold">Per day</h2>
                <div class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-sm tabular-nums">
                        <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                            <tr>
                                <th class="px-3 py-2 font-medium">Date</th>
                                <th class="px-3 py-2 text-right font-medium">Generations</th>
                                <th class="px-3 py-2 text-right font-medium">Credits charged</th>
                                <th class="px-3 py-2 text-right font-medium">Provider cost</th>
                                <th class="px-3 py-2 text-right font-medium">Profit</th>
                                <th class="px-3 py-2 text-right font-medium">Pixelforge generations</th>
                                <th class="px-3 py-2 text-right font-medium">Pixelforge cost</th>
                                <th class="px-3 py-2 text-center font-medium">Match</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr
                                v-for="day in days"
                                :key="day.date"
                                :class="{ 'text-muted-foreground': day.generations === 0 && !day.pixelforge_generations }"
                            >
                                <td class="whitespace-nowrap px-3 py-2">{{ day.date }}</td>
                                <td class="px-3 py-2 text-right">{{ day.generations }}</td>
                                <td class="px-3 py-2 text-right" :title="day.charged.exact">{{ day.charged.formatted }}</td>
                                <td class="px-3 py-2 text-right" :title="day.provider_cost.exact">{{ day.provider_cost.formatted }}</td>
                                <td class="px-3 py-2 text-right" :title="day.profit.exact">{{ day.profit.formatted }}</td>
                                <td class="px-3 py-2 text-right">{{ day.pixelforge_generations ?? '—' }}</td>
                                <td class="px-3 py-2 text-right" :title="day.pixelforge_cost?.exact">{{ day.pixelforge_cost?.formatted ?? '—' }}</td>
                                <td class="px-3 py-2 text-center">
                                    <span v-if="day.matches === true" class="text-green-600" title="Matches to the nanodollar">✓</span>
                                    <span v-else-if="day.matches === false" class="font-semibold text-red-600" title="Does not match">✗</span>
                                    <span v-else class="text-muted-foreground">—</span>
                                </td>
                            </tr>
                        </tbody>
                        <tfoot class="border-t bg-muted/50 font-semibold">
                            <tr>
                                <td class="px-3 py-2">Total</td>
                                <td class="px-3 py-2 text-right">{{ totals.generations }}</td>
                                <td class="px-3 py-2 text-right" :title="totals.charged.exact">{{ totals.charged.formatted }}</td>
                                <td class="px-3 py-2 text-right" :title="totals.provider_cost.exact">{{ totals.provider_cost.formatted }}</td>
                                <td class="px-3 py-2 text-right" :title="totals.profit.exact">{{ totals.profit.formatted }}</td>
                                <td class="px-3 py-2 text-right">{{ totals.pixelforge_generations ?? '—' }}</td>
                                <td class="px-3 py-2 text-right" :title="totals.pixelforge_cost?.exact">
                                    {{ totals.pixelforge_cost?.formatted ?? '—' }}
                                </td>
                                <td class="px-3 py-2 text-center">
                                    <span v-if="totals.matches === true" class="text-green-600">✓</span>
                                    <span v-else-if="totals.matches === false" class="text-red-600">✗</span>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>

            <section>
                <h2 class="mb-2 font-semibold">Per user per day</h2>
                <p v-if="userDays.length === 0" class="text-sm text-muted-foreground">No billed generations in this range.</p>
                <div v-else class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-sm tabular-nums">
                        <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
                            <tr>
                                <th class="px-3 py-2 font-medium">Date</th>
                                <th class="px-3 py-2 font-medium">User</th>
                                <th class="px-3 py-2 text-right font-medium">Generations</th>
                                <th class="px-3 py-2 text-right font-medium">Credits charged</th>
                                <th class="px-3 py-2 text-right font-medium">Provider cost</th>
                                <th class="px-3 py-2 text-right font-medium">Profit</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr v-for="row in userDays" :key="`${row.date}-${row.user}`">
                                <td class="whitespace-nowrap px-3 py-2">{{ row.date }}</td>
                                <td class="px-3 py-2">{{ row.user }}</td>
                                <td class="px-3 py-2 text-right">{{ row.generations }}</td>
                                <td class="px-3 py-2 text-right" :title="row.charged.exact">{{ row.charged.formatted }}</td>
                                <td class="px-3 py-2 text-right" :title="row.provider_cost.exact">{{ row.provider_cost.formatted }}</td>
                                <td class="px-3 py-2 text-right" :title="row.profit.exact">{{ row.profit.formatted }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
