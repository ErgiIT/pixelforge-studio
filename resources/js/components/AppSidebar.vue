<script setup lang="ts">
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { ChartColumn, History, Sparkles } from 'lucide-vue-next';
import { computed } from 'vue';
import AppLogo from './AppLogo.vue';

const baseNavItems: NavItem[] = [
    {
        title: 'Generate',
        href: '/generate',
        icon: Sparkles,
    },
    {
        title: 'History',
        href: '/generations',
        icon: History,
    },
];

const isAdmin = computed(() => Boolean((usePage().props.auth as { isAdmin?: boolean }).isAdmin));

const mainNavItems = computed<NavItem[]>(() =>
    isAdmin.value ? [...baseNavItems, { title: 'Admin report', href: '/admin/report', icon: ChartColumn }] : baseNavItems,
);
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="route('generations.create')">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
