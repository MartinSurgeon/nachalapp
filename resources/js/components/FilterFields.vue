<script setup>
import { ref } from 'vue';
import Icon from './Icon.vue';
import { matchesWords, toggleFilter } from '../people-filter';

/*
  The choices in a filter, part by part (filterSections in people-filter.js). Each says how many
  people it would list with what's chosen in the other parts; one that would list nobody can't be
  tapped. A part with many choices, like areas, shows its first few, and can be searched.
*/
const props = defineProps({ sections: { type: Array, required: true } });
const filters = defineModel({ type: Object, required: true });

const FIRST = 8;
const opened = ref({});
const finding = ref({});

function shown(section) {
    if (section.options.length <= FIRST + 1) return section.options;
    if (!opened.value[section.key]) return section.options.filter((o, i) => i < FIRST || o.on);
    const typed = finding.value[section.key] ?? '';
    return section.options.filter((o) => matchesWords(o.label, typed));
}
</script>

<template>
    <div class="space-y-6">
        <p v-if="!props.sections.length" class="text-ink-soft">
            There's nothing to filter by yet. Choices appear as people get an area, a ministry or a date of birth.
        </p>
        <fieldset v-for="section in props.sections" :key="section.key" class="min-w-0">
            <legend class="font-bold">{{ section.title }}</legend>
            <input
                v-if="opened[section.key]"
                v-model="finding[section.key]"
                type="search"
                class="field-input mt-2"
                :aria-label="`Find in ${section.title.toLowerCase()}`"
                placeholder="Type to find one"
                autocomplete="off"
            />
            <div class="mt-2 flex flex-wrap gap-2">
                <button
                    v-for="option in shown(section)"
                    :key="option.value"
                    type="button"
                    role="checkbox"
                    class="chip gap-1.5 px-3.5 disabled:opacity-50"
                    :aria-checked="option.on"
                    :disabled="!option.count && !option.on"
                    @click="filters = toggleFilter(filters, section.key, option.value)"
                >
                    <Icon v-if="option.on" name="check" class="-ml-1 size-4" />
                    <span class="min-w-0">{{ option.label }}</span>
                    <span class="text-meta font-normal tabular-nums" :class="option.on ? '' : 'text-ink-soft'">{{ option.count }}</span>
                </button>
                <button
                    v-if="!opened[section.key] && shown(section).length < section.options.length"
                    type="button"
                    class="chip px-3.5 text-brand"
                    :aria-label="`Show all ${section.options.length} choices for ${section.title.toLowerCase()}`"
                    @click="opened[section.key] = true"
                >
                    Show all {{ section.options.length }}
                </button>
            </div>
            <p v-if="!shown(section).length" class="text-meta text-ink-soft">Nothing here matches “{{ finding[section.key] }}”.</p>
        </fieldset>
    </div>
</template>
