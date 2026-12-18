<script setup lang="ts">
import { landing, legal } from '~/constants/strings'
</script>

<template>
  <!-- =======================================================================
       FINAL CALL TO ACTION
       ======================================================================= -->
  <section class="mx-auto max-w-6xl px-4 pt-6 pb-[max(4rem,calc(2rem+env(safe-area-inset-bottom)))] sm:px-6 sm:pt-8 sm:pb-20">
    <div class="relative overflow-hidden rounded-3xl border border-[var(--line-strong)] bg-[var(--surface-strong)] px-5 py-10 text-center sm:px-12 sm:py-20">
      <div
        class="pointer-events-none absolute inset-0 opacity-30"
        style="background: radial-gradient(circle at 50% 0%, var(--accent) 0%, transparent 68%)"
        aria-hidden="true"
      />

      <div class="relative z-10 mx-auto max-w-2xl space-y-5 sm:space-y-6">
        <p class="label text-[var(--accent)]">{{ landing.cta.eyebrow }}</p>
        <h2 class="display text-[clamp(1.625rem,1.2rem+2vw,3rem)] leading-[1.25]">
          {{ landing.cta.title }}
        </h2>
        <p class="text-[0.9375rem] leading-[1.8] text-[var(--ink-muted)] sm:text-[1rem]">
          {{ landing.cta.subtitle }}
        </p>

        <div class="flex flex-col items-stretch justify-center gap-3 pt-2 sm:flex-row sm:flex-wrap sm:items-center sm:gap-4 sm:pt-3">
          <UiButtonLink to="/register" variant="primary" size="lg">
            {{ landing.cta.primary }}
          </UiButtonLink>
          <UiButtonLink to="/login" variant="quiet" size="lg">
            {{ landing.cta.secondary }}
          </UiButtonLink>
        </div>
      </div>
    </div>

    <footer class="mt-10 flex flex-wrap items-center justify-between gap-4 border-t border-[var(--line)] pt-5 text-[0.8125rem] text-[var(--ink-faint)] sm:mt-12 sm:pt-6">
      <span class="display text-[0.9375rem] text-[var(--ink-muted)]">Kirie</span>
      <nav class="flex flex-wrap items-center gap-4 sm:gap-5">
        <NuxtLink to="/privacy" class="inline-flex min-h-11 items-center transition-colors hover:text-[var(--ink)]">
          {{ legal.links.privacy }}
        </NuxtLink>
        <NuxtLink to="/terms" class="inline-flex min-h-11 items-center transition-colors hover:text-[var(--ink)]">
          {{ legal.links.terms }}
        </NuxtLink>
      </nav>
    </footer>
  </section>
</template>
