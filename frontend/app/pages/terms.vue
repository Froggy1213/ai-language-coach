<script setup lang="ts">
import { legal } from '~/constants/strings'

const copy = legal.terms
</script>

<template>
  <section class="mx-auto max-w-3xl space-y-8">
    <PageHeader :eyebrow="copy.eyebrow" :title="copy.title" :lead="copy.lead" />

    <p class="text-[0.8125rem] text-[var(--ink-faint)]">{{ copy.updatedAt }}</p>

    <div class="space-y-6">
      <article
        v-for="section in copy.sections"
        :key="section.title"
        class="space-y-3 rounded-3xl border border-[var(--line)] bg-[var(--surface)] p-5 sm:p-7"
      >
        <h2 class="display text-[1.1875rem] leading-snug break-words">{{ section.title }}</h2>
        <p class="text-[0.9375rem] leading-[1.85] break-words text-[var(--ink-muted)]">{{ section.body }}</p>

        <ul
          v-if="section.items.length > 0"
          class="space-y-2 border-t border-[var(--line)] pt-3 text-[0.875rem] leading-[1.75] text-[var(--ink-muted)]"
        >
          <li v-for="item in section.items" :key="item" class="flex items-start gap-2.5">
            <span class="mt-2 size-1.5 shrink-0 rounded-full bg-[var(--accent)]" />
            <span class="min-w-0 break-words">{{ item }}</span>
          </li>
        </ul>
      </article>
    </div>

    <footer class="flex flex-wrap items-center justify-between gap-4 border-t border-[var(--line)] pt-5 text-[0.8125rem] text-[var(--ink-faint)] sm:pt-6">
      <div class="flex flex-wrap items-center gap-5">
        <NuxtLink to="/privacy" class="inline-flex min-h-11 items-center transition-colors hover:text-[var(--ink)]">
          {{ legal.links.privacy }}
        </NuxtLink>
      </div>
      <NuxtLink to="/" class="inline-flex min-h-11 items-center text-[var(--accent)] underline-offset-4 hover:underline">
        {{ legal.links.backHome }}
      </NuxtLink>
    </footer>
  </section>
</template>
