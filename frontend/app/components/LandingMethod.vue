<script setup lang="ts">
import { landing } from '~/constants/strings'
</script>

<template>
  <!-- =======================================================================
       WHY KIRIE WORKS (#method) — Scroll Entry/Exit Cards
       ======================================================================= -->
  <section id="method" class="mx-auto max-w-6xl space-y-10 border-t border-[var(--line)] px-4 py-16 sm:space-y-12 sm:px-6 sm:py-24 md:py-32">
    <div class="max-w-2xl space-y-3">
      <p class="label text-[var(--accent)]">{{ landing.pillars.eyebrow }}</p>
      <h2 class="display text-[clamp(1.5rem,1.25rem+1.8vw,2.75rem)] leading-[1.25]">
        {{ landing.pillars.title }}
      </h2>
      <p class="text-[0.9375rem] leading-[1.8] text-[var(--ink-muted)] sm:text-[1rem]">
        {{ landing.pillars.subtitle }}
      </p>
    </div>

    <div class="grid gap-5 sm:gap-6 md:grid-cols-3">
      <article
        v-for="item in landing.pillars.items"
        :key="item.num"
        class="scroll-reveal-card flex flex-col justify-between rounded-3xl border border-[var(--line)] bg-[var(--surface)] p-5 sm:p-7"
      >
        <div class="space-y-3.5 sm:space-y-4">
          <span class="tnum font-mono text-[0.75rem] tracking-[0.14em] text-[var(--accent)]">
            PILLAR {{ item.num }}
          </span>
          <h3 class="display text-[1.25rem] leading-[1.35] sm:text-[1.375rem]">{{ item.title }}</h3>
          <p class="text-[0.9375rem] leading-[1.8] text-[var(--ink-muted)]">
            {{ item.body }}
          </p>
        </div>

        <div class="mt-7 border-t border-[var(--line)] pt-5 sm:mt-8">
          <p class="tnum display text-[2rem] leading-none text-[var(--accent)] sm:text-[2.25rem]">{{ item.metric }}</p>
          <p class="mt-1.5 text-[0.8125rem] text-[var(--ink-faint)]">{{ item.metricLabel }}</p>
        </div>
      </article>
    </div>
  </section>
</template>
