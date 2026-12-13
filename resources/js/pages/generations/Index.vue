<script setup lang="ts">
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { type Money } from '@/lib/money';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { ImageOff, Loader2, XCircle } from 'lucide-vue-next';
import { onBeforeUnmount, watch } from 'vue';

interface GenerationRow {
    id: number;
    prompt: string;
    size: string;
    quality: string;
    reference_image_count: number;
    status: 'queued' | 'processing' | 'succeeded' | 'failed';
    is_final: boolean;
    image_url: string | null;
    image_expired: boolean;
    estimated: Money;
    max: Money;
    charged: Money | null;
    error: string | null;
    created_at: string;
}

const props = defineProps<{
    generations: {
        data: GenerationRow[];
        links: { prev: string | null; next: string | null };
        meta: { current_page: number; last_page: number };
    };
    hasUnfinished: boolean;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'History', href: '/generations' }];

const badgeClasses: Record<GenerationRow['status'], string> = {
    queued: 'bg-neutral-100 text-neutral-700 dark:bg-neutral-800 dark:text-neutral-300',
    processing: 'bg-blue-100 text-blue-800 dark:bg-blue-950 dark:text-blue-300',
    succeeded: 'bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-300',
    failed: 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300',
};

// While anything is unfinished, ask the server for fresh rows every 3 seconds.
// `only` is like a partial reload: Laravel re-runs just these two props, not the whole page.
let timer: ReturnType<typeof setInterval> | null = null;

function stopPolling() {
    if (timer) {
        clearInterval(timer);
        timer = null;
    }
}

watch(
    () => props.hasUnfinished,
    (unfinished) => {
        stopPolling();
        if (unfinished) {
            timer = setInterval(() => router.reload({ only: ['generations', 'hasUnfinished'] }), 3000);
        }
    },
    { immediate: true },
);

onBeforeUnmount(stopPolling);

const formatDate = (iso: string) => new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
</script>

<template>
    <Head title="History" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="space-y-4 p-4">
            <div v-if="generations.data.length === 0" class="rounded-xl border p-8 text-center">
                <p class="text-muted-foreground">No generations yet.</p>
                <Button as-child class="mt-4">
                    <Link :href="route('generations.create')">Generate your first image</Link>
                </Button>
            </div>

            <ul v-else class="divide-y rounded-xl border">
                <li v-for="generation in generations.data" :key="generation.id" class="flex gap-4 p-4">
                    <div class="flex size-24 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-muted text-muted-foreground">
                        <a v-if="generation.image_url" :href="generation.image_url" target="_blank" rel="noopener">
                            <img :src="generation.image_url" :alt="generation.prompt" class="size-24 object-cover" />
                        </a>
                        <div v-else-if="generation.image_expired" class="flex flex-col items-center gap-1 p-2 text-center text-xs">
                            <ImageOff class="size-5" />
                            Image link expired
                        </div>
                        <XCircle v-else-if="generation.status === 'failed'" class="size-6" />
                        <Loader2 v-else class="size-6 animate-spin" />
                    </div>

                    <div class="min-w-0 flex-1 space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span
                                class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium capitalize"
                                :class="badgeClasses[generation.status]"
                            >
                                <Loader2 v-if="generation.status === 'processing'" class="size-3 animate-spin" />
                                {{ generation.status }}
                            </span>
                            <span class="text-xs text-muted-foreground">
                                {{ generation.size }} · <span class="capitalize">{{ generation.quality }}</span>
                                <template v-if="generation.reference_image_count">
                                    · {{ generation.reference_image_count }} reference image(s)</template
                                >
                                · {{ formatDate(generation.created_at) }}
                            </span>
                        </div>

                        <p class="line-clamp-2 text-sm">{{ generation.prompt }}</p>

                        <p v-if="generation.error" class="text-sm text-red-700 dark:text-red-400">{{ generation.error }} Not charged.</p>

                        <p class="text-xs tabular-nums text-muted-foreground">
                            Estimated <span :title="generation.estimated.exact">{{ generation.estimated.formatted }}</span> (at most
                            <span :title="generation.max.exact">{{ generation.max.formatted }}</span
                            >)
                            <template v-if="generation.status === 'succeeded' && generation.charged">
                                ·
                                <span class="font-medium text-foreground"
                                    >Charged <span :title="generation.charged.exact">{{ generation.charged.formatted }}</span></span
                                >
                            </template>
                            <template v-else-if="generation.status === 'failed'">
                                · <span class="font-medium text-foreground">Not charged</span></template
                            >
                            <template v-else> · Charged when it finishes</template>
                        </p>
                    </div>
                </li>
            </ul>

            <div v-if="generations.meta.last_page > 1" class="flex items-center justify-between text-sm">
                <Button variant="outline" size="sm" :disabled="!generations.links.prev" as-child>
                    <Link v-if="generations.links.prev" :href="generations.links.prev" preserve-scroll>Newer</Link>
                    <span v-else>Newer</span>
                </Button>
                <span class="text-muted-foreground">Page {{ generations.meta.current_page }} of {{ generations.meta.last_page }}</span>
                <Button variant="outline" size="sm" :disabled="!generations.links.next" as-child>
                    <Link v-if="generations.links.next" :href="generations.links.next" preserve-scroll>Older</Link>
                    <span v-else>Older</span>
                </Button>
            </div>
        </div>
    </AppLayout>
</template>
