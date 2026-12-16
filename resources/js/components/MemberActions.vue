<script setup>
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import Icon from './Icon.vue';
import Sheet from './Sheet.vue';
import { can } from '../auth';
import { restoreMember } from '../members';
import { contactLinks } from '../phone';
import { toast } from '../toast';
import { fullName } from '../util';

/*
  Everything you can do with one person, opened by pressing and holding their row
  (or right-clicking it on a computer).
*/
const props = defineProps({
    member: { type: Object, default: null },
    open: { type: Boolean, default: false },
});
const emit = defineEmits(['close', 'archive']);
const router = useRouter();

const actions = computed(() => {
    const m = props.member;
    if (!m) return [];
    const links = contactLinks(m.phone);
    const list = [{ key: 'open', label: 'Open their page', icon: 'account' }];
    if (links) {
        list.push({ key: 'call', label: `Call ${m.first_name}`, icon: 'call', href: links.call });
        list.push({ key: 'whatsapp', label: 'WhatsApp', icon: 'whatsapp', href: links.whatsapp, external: true });
    }
    if (!m.archived_at) list.push({ key: 'note', label: 'Write a follow-up note', icon: 'note' });
    if (can('archive_members')) {
        list.push(m.archived_at
            ? { key: 'restore', label: 'Bring back to the lists', icon: 'restore' }
            : { key: 'archive', label: 'Archive', icon: 'archive' });
    }
    return list;
});

async function run(action) {
    const m = props.member;
    emit('close');
    if (action.key === 'open') router.push(`/members/${m.id}`);
    else if (action.key === 'note') router.push({ path: `/members/${m.id}`, query: { note: 'new' } });
    else if (action.key === 'archive') emit('archive', m);
    else if (action.key === 'restore') {
        await restoreMember(m);
        toast(`${fullName(m)} is back on the lists`);
    }
}
</script>

<template>
    <Sheet :open="open && Boolean(member)" :title="member ? fullName(member) : ''" @close="emit('close')">
        <ul class="mt-4 grid gap-2">
            <li v-for="action in actions" :key="action.key">
                <a
                    v-if="action.href"
                    :href="action.href"
                    :target="action.external ? '_blank' : undefined"
                    :rel="action.external ? 'noopener' : undefined"
                    class="option w-full gap-3"
                    @click="emit('close')"
                >
                    <Icon :name="action.icon" class="size-5 shrink-0 text-brand" />
                    {{ action.label }}
                </a>
                <button v-else type="button" class="option w-full gap-3" @click="run(action)">
                    <Icon :name="action.icon" class="size-5 shrink-0" :class="action.key === 'archive' ? 'text-umber' : 'text-brand'" />
                    {{ action.label }}
                </button>
            </li>
        </ul>
    </Sheet>
</template>
