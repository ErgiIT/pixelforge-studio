<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { characterCount, estimate, TOKEN_TYPES, type EstimatorConfig, type TokenType } from '@/lib/estimate';
import { exactNano, formatNano, type Money } from '@/lib/money';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Plus, X } from 'lucide-vue-next';
import { computed, nextTick, ref } from 'vue';

const props = defineProps<{
    estimator: EstimatorConfig | null;
    balance: Money;
    available: Money;
    reserved: Money;
    creditPackages: number[];
    sizes: string[];
    qualities: string[];
    maxPromptLength: number;
    maxReferenceImages: number;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Generate', href: '/generate' }];

const sizeLabels: Record<string, string> = {
    '1024x1024': '1024 × 1024 (square)',
    '1536x1024': '1536 × 1024 (landscape)',
    '1024x1536': '1024 × 1536 (portrait)',
};

const tokenLabels: Record<TokenType, string> = {
    input_text_tokens: 'Prompt text',
    input_image_tokens: 'Reference images',
    output_tokens: 'Image output',
    reasoning_tokens: 'Reasoning',
};

// A fake purchase. Like a normal form POST: Laravel redirects back and the page props refresh.
const buyingDollars = ref<number | null>(null);

function buyCredits(dollars: number) {
    buyingDollars.value = dollars;
    router.post(route('credits.store'), { dollars }, { preserveScroll: true, preserveState: true, onFinish: () => (buyingDollars.value = null) });
}

const form = useForm({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [] as string[],
});

const promptLength = computed(() => characterCount(form.prompt));

// Like a computed attribute on a model: re-runs whenever the form fields change.
const cost = computed(() => (props.estimator ? estimate(props.estimator, form.prompt, form.quality, form.size, form.reference_images.length) : null));

const availableNano = computed(() => BigInt(props.available.nano));

const blockReason = computed((): string | null => {
    if (!props.estimator) {
        return "We couldn't load Pixelforge's prices. Try again in a minute.";
    }
    if (promptLength.value > props.maxPromptLength) {
        return `The prompt is too long: ${promptLength.value} of ${props.maxPromptLength} characters.`;
    }
    if (cost.value && cost.value.maxChargeNano > availableNano.value) {
        const available = availableNano.value < 0n ? 0n : availableNano.value;
        return `This could cost up to ${formatNano(cost.value.maxChargeNano)}; you have ${formatNano(available)} available.`;
    }
    return null;
});

const canSubmit = computed(() => blockReason.value === null && form.prompt.trim() !== '' && !form.processing);

async function addReferenceImage() {
    if (form.reference_images.length >= props.maxReferenceImages) {
        return;
    }
    form.reference_images.push('');
    // Wait for Vue to draw the new field, then put the cursor in it.
    await nextTick();
    document.getElementById(`reference-image-${form.reference_images.length - 1}`)?.focus();
}

function removeReferenceImage(index: number) {
    form.reference_images.splice(index, 1);
}

function submit() {
    form.post(route('generations.store'), { preserveScroll: true });
}
</script>

<template>
    <Head title="Generate" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid gap-6 p-4 lg:grid-cols-[1fr_22rem]">
            <form class="space-y-6" @submit.prevent="submit">
                <div class="grid gap-2">
                    <div class="flex items-baseline justify-between">
                        <Label for="prompt">Prompt</Label>
                        <span class="text-xs tabular-nums" :class="promptLength > maxPromptLength ? 'text-red-600' : 'text-muted-foreground'">
                            {{ promptLength }} / {{ maxPromptLength }}
                        </span>
                    </div>
                    <textarea
                        id="prompt"
                        v-model="form.prompt"
                        rows="6"
                        placeholder="A lighthouse on a cliff at dusk, oil painting"
                        class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    />
                    <InputError :message="form.errors.prompt" />
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="size">Size</Label>
                        <select id="size" v-model="form.size" class="h-10 rounded-md border border-input bg-background px-3 text-sm">
                            <option v-for="size in sizes" :key="size" :value="size">{{ sizeLabels[size] ?? size }}</option>
                        </select>
                        <InputError :message="form.errors.size" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="quality">Quality</Label>
                        <select id="quality" v-model="form.quality" class="h-10 rounded-md border border-input bg-background px-3 text-sm capitalize">
                            <option v-for="quality in qualities" :key="quality" :value="quality">{{ quality }}</option>
                        </select>
                        <InputError :message="form.errors.quality" />
                    </div>
                </div>

                <div class="grid gap-2">
                    <Label
                        >Reference images <span class="font-normal text-muted-foreground">(optional, up to {{ maxReferenceImages }})</span></Label
                    >
                    <div v-for="(_, index) in form.reference_images" :key="index" class="grid gap-1">
                        <div class="flex gap-2">
                            <Input
                                :id="`reference-image-${index}`"
                                v-model="form.reference_images[index]"
                                type="url"
                                placeholder="https://example.com/photo.png"
                            />
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                :aria-label="`Remove reference image ${index + 1}`"
                                @click="removeReferenceImage(index)"
                            >
                                <X />
                            </Button>
                        </div>
                        <InputError :message="(form.errors as Record<string, string>)[`reference_images.${index}`]" />
                    </div>
                    <InputError :message="form.errors.reference_images" />
                    <div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            :disabled="form.reference_images.length >= maxReferenceImages"
                            @click="addReferenceImage"
                        >
                            <Plus /> Add reference image
                        </Button>
                    </div>
                </div>

                <div class="space-y-2">
                    <InputError :message="(form.errors as Record<string, string>).balance" />
                    <InputError :message="(form.errors as Record<string, string>).pricing" />
                    <p v-if="blockReason" class="text-sm text-amber-700 dark:text-amber-400">{{ blockReason }}</p>
                    <Button type="submit" :disabled="!canSubmit">
                        {{ form.processing ? 'Sending…' : 'Generate' }}
                    </Button>
                </div>
            </form>

            <aside class="space-y-4">
                <div class="rounded-xl border p-4">
                    <p class="text-sm text-muted-foreground">Available credit</p>
                    <p class="text-2xl font-semibold tabular-nums" :title="available.exact">{{ available.formatted }}</p>
                    <p v-if="reserved.nano !== '0'" class="mt-1 text-xs text-muted-foreground">
                        Balance <span :title="balance.exact">{{ balance.formatted }}</span
                        >, of which <span :title="reserved.exact">{{ reserved.formatted }}</span> is held for unfinished generations.
                    </p>
                    <p class="mt-3 text-sm font-medium">Buy credits</p>
                    <div class="mt-2 flex gap-2">
                        <Button
                            v-for="dollars in creditPackages"
                            :key="dollars"
                            variant="outline"
                            size="sm"
                            :disabled="buyingDollars !== null"
                            @click="buyCredits(dollars)"
                        >
                            +${{ dollars }}
                        </Button>
                    </div>
                    <p class="mt-2 text-xs text-muted-foreground">Demo only: no payment is taken.</p>
                </div>

                <div class="rounded-xl border p-4">
                    <p class="text-sm text-muted-foreground">Estimated price</p>
                    <template v-if="cost">
                        <p class="mt-1 text-lg font-semibold tabular-nums">
                            About <span :title="exactNano(cost.expectedChargeNano)">{{ formatNano(cost.expectedChargeNano) }}</span>
                            <span class="font-normal text-muted-foreground"> · at most </span>
                            <span :title="exactNano(cost.maxChargeNano)">{{ formatNano(cost.maxChargeNano) }}</span>
                        </p>

                        <table class="mt-3 w-full text-xs">
                            <thead class="text-muted-foreground">
                                <tr>
                                    <th class="pb-1 text-left font-normal">Tokens</th>
                                    <th class="pb-1 text-right font-normal">Expected</th>
                                    <th class="pb-1 text-right font-normal">Max</th>
                                    <th class="pb-1 text-right font-normal">$ / 1M</th>
                                </tr>
                            </thead>
                            <tbody class="tabular-nums">
                                <tr v-for="type in TOKEN_TYPES" :key="type">
                                    <td>{{ tokenLabels[type] }}</td>
                                    <td class="text-right">{{ cost.expectedTokens[type].toLocaleString() }}</td>
                                    <td class="text-right">{{ cost.maxTokens[type].toLocaleString() }}</td>
                                    <td class="text-right text-muted-foreground">{{ estimator?.rates[type] }}</td>
                                </tr>
                            </tbody>
                        </table>

                        <p class="mt-3 text-xs text-muted-foreground">
                            Includes our {{ estimator?.markup_percent }}% fee. You pay the actual cost once it finishes. Failed generations are free.
                        </p>
                    </template>
                    <p v-else class="mt-1 text-sm">Prices are unavailable right now.</p>
                </div>
            </aside>
        </div>
    </AppLayout>
</template>
