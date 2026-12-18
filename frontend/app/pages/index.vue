<script setup lang="ts">
import { useMutation, useQuery } from '@urql/vue'
import { DISMISS_CALIBRATION_NOTICE_MUTATION, DUE_REVIEWS_QUERY } from '~/graphql/documents'
import type { ReviewItem } from '~/types/graphql'
import { graphQLErrorMessageFor } from '~/utils/graphql-error'
import { greetingFor, COUNTER } from '~/utils/format'
import { roadmap as roadmapCopy, today } from '~/constants/strings'

/**
 * 今日 — the daily entry point.
 *
 * This is a **Decide/Learn** surface with exactly one decision on it: speak now,
 * or do something else. Everything above the fold answers "what is next" and
 * nothing else; the numbers sit below as context, not as a dashboard.
 */
const { user, refresh } = useAuth()
const route = useRoute()

const dismissMutation = useMutation(DISMISS_CALIBRATION_NOTICE_MUTATION)
const dismissingCalibration = ref(false)

const showCalibratedNotice = computed(() => {
  const current = user.value
  return Boolean(
    current?.lastCalibratedAt
    && !current.calibrationDismissedAt
    && current.previousLevel
    && current.previousLevel !== current.currentLevel,
  )
})

const calibrationRemaining = computed(() => {
  const current = user.value
  if (!current?.levelSource || current.levelSource === 'calibrated') {
    return 0
  }

  const target = current.calibrationTargetCount ?? 0
  const done = current.calibrationSessionsCount ?? 0
  return Math.max(0, target - done)
})

async function dismissCalibration(): Promise<void> {
  if (dismissingCalibration.value) {
    return
  }

  dismissingCalibration.value = true
  try {
    await dismissMutation.executeMutation({})
    await refresh()
  } finally {
    dismissingCalibration.value = false
  }
}

const showLanding = computed(
  () => !user.value || route.query.preview === 'landing',
)

const {
  roadmap,
  readyCard,
  completedCount,
  totalCount,
  isComplete,
  building,
  buildError,
  buildRoadmap,
  fetching,
  error,
} = useRoadmap({ pause: showLanding })

const { data: reviewsData } = useQuery<{ dueReviews: ReviewItem[] }>({
  query: DUE_REVIEWS_QUERY,
  pause: showLanding,
  requestPolicy: 'cache-and-network',
  context: {
    additionalTypenames: ['ReviewItem'],
  },
})

const dueCount = computed(() => reviewsData.value?.dueReviews?.length ?? 0)

const greeting = computed(() => greetingFor())

const dateLabel = computed(() =>
  new Intl.DateTimeFormat('ja-JP', {
    month: 'long',
    day: 'numeric',
    weekday: 'long',
  }).format(new Date()),
)

const firstName = computed(() => user.value?.name?.split(/\s+/)[0] ?? '')
</script>

<template>
  <LandingScrollytelling v-if="showLanding" />

  <template v-else>
    <section class="space-y-8 sm:space-y-10">
      <header class="space-y-1.5">
        <p class="label">{{ dateLabel }}</p>
        <h1 class="display text-[1.5rem] leading-[1.3] tracking-[0.02em] break-words sm:text-[2rem]">
          {{ firstName ? today.greetingWithName(greeting, firstName) : greeting }}
        </h1>
      </header>

      <UiNotice
        v-if="showCalibratedNotice && user?.previousLevel"
        tone="success"
        :title="today.calibration.adjustedTitle"
        :message="today.calibration.adjustedBody(user.previousLevel, user.currentLevel)"
        data-testid="calibration-adjusted-notice"
      >
        <template #actions>
          <UiButtonLink to="/roadmap" variant="quiet" size="sm">
            {{ today.calibration.viewRoadmap }}
          </UiButtonLink>
          <UiButton
            variant="ghost"
            size="sm"
            :loading="dismissingCalibration"
            data-testid="dismiss-calibration-notice"
            @click="dismissCalibration"
          >
            {{ today.calibration.dismiss }}
          </UiButton>
        </template>
      </UiNotice>

      <p v-if="fetching && !roadmap" class="flex items-center gap-3 text-[0.9375rem] text-[var(--ink-muted)]">
        <UiSpinner />
        {{ today.continueLabel }}…
      </p>

      <UiNotice
        v-else-if="error && !roadmap"
        :message="graphQLErrorMessageFor(error, { fallback: roadmapCopy.loadError })"
      />

      <!-- A roadmap exists: the only thing worth showing is the next lesson. -->
      <template v-else-if="roadmap && readyCard">
        <article class="rise overflow-hidden rounded-3xl border border-[var(--line)] bg-[var(--surface)]">
          <!-- A wash of the accent at the top edge, so the card reads as active
               without a border colour doing all the work. -->
          <div class="h-px w-full bg-gradient-to-r from-transparent via-[var(--accent)] to-transparent opacity-60" />

          <div class="space-y-5 p-5 sm:p-7">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
              <p class="label">{{ today.continueLabel }}</p>
              <span class="tnum text-[0.75rem] text-[var(--ink-faint)]">
                #{{ readyCard.orderIndex }}<template v-if="readyCard.grammarPoint.level"> · {{ readyCard.grammarPoint.level }}</template> · {{ readyCard.grammarPoint.category }}
              </span>
              <span
                v-if="readyCard.needsPractice"
                class="rounded-full bg-[color-mix(in_oklab,var(--color-amber-bright)_18%,transparent)] px-2.5 py-0.5 text-[0.6875rem] font-semibold tracking-[0.06em] text-[var(--color-amber-bright)] [.theme-light_&]:text-[oklch(0.52_0.14_70)]"
                data-testid="today-weak-spot-badge"
              >
                {{ today.weakSpotLabel }}
              </span>
            </div>

            <div class="space-y-1.5">
              <h2 class="display text-[1.375rem] leading-snug tracking-[0.01em] break-words sm:text-[1.75rem]">
                {{ readyCard.grammarPoint.title }}
              </h2>
              <p
                v-if="readyCard.needsPractice"
                class="text-[0.8125rem] leading-[1.7] text-[var(--color-amber-bright)] [.theme-light_&]:text-[oklch(0.52_0.14_70)]"
                data-testid="today-weak-spot-hint"
              >
                {{ today.weakSpotHint }}
              </p>
            </div>

            <p class="rounded-2xl bg-[var(--surface-sunken)] px-4 py-3.5 text-[0.9375rem] leading-[1.8] break-words text-[var(--ink-muted)]">
              {{ readyCard.practicePrompt }}
            </p>

            <div class="flex flex-col gap-2.5 pt-1 sm:flex-row sm:flex-wrap sm:items-center sm:gap-3">
              <UiButtonLink :to="`/lesson/${readyCard.id}`" variant="primary" size="lg" class="w-full sm:w-auto">
                {{ today.talkCta }}
              </UiButtonLink>
              <UiButtonLink to="/roadmap" variant="ghost" size="lg" class="w-full sm:w-auto">
                {{ today.roadmapLink }}
              </UiButtonLink>
            </div>
          </div>
        </article>
      </template>

      <!-- Roadmap finished: celebrate once, then point at review. -->
      <UiNotice v-else-if="roadmap && isComplete" tone="success" :title="today.allDone">
        {{ today.allDoneBody }}
      </UiNotice>

      <!-- No roadmap yet: one decision, two honest paths to it. -->
      <article v-else-if="!fetching" class="space-y-5 rounded-3xl border border-[var(--line)] bg-[var(--surface)] p-5 sm:p-7">
        <div class="space-y-2">
          <h2 class="display text-[1.375rem] leading-snug">{{ today.noRoadmap }}</h2>
          <p class="max-w-[44ch] text-[0.9375rem] leading-[1.8] text-[var(--ink-muted)]">
            {{ today.noRoadmapBody }}
          </p>
        </div>

        <UiNotice v-if="buildError" :message="buildError" />

        <div class="flex flex-col gap-2.5 sm:flex-row sm:flex-wrap sm:items-center sm:gap-3">
          <UiButtonLink to="/level" variant="primary" size="lg" class="w-full sm:w-auto">
            {{ today.takeAssessment }}
          </UiButtonLink>
          <UiButton variant="quiet" size="lg" class="w-full sm:w-auto" :loading="building" @click="buildRoadmap">
            {{ building ? roadmapCopy.building : today.buildFirst }}
          </UiButton>
        </div>
      </article>
    </section>

    <!-- Context, not a dashboard: three facts the learner might act on. -->
    <section v-if="roadmap" class="mt-10 grid grid-cols-2 gap-x-5 gap-y-6 border-t border-[var(--line)] pt-7 sm:mt-12 sm:grid-cols-3 sm:gap-x-6 sm:gap-y-8 sm:pt-8">
      <div class="min-w-0 space-y-1.5">
        <p class="label">{{ today.stats.progress }}</p>
        <p class="tnum display text-[1.5rem] leading-none">
          {{ completedCount }}<span class="text-[1rem] text-[var(--ink-faint)]"> / {{ totalCount }}</span>
        </p>
        <UiProgress :value="completedCount" :total="totalCount" />
      </div>

      <NuxtLink to="/review" class="group block min-h-11 min-w-0 space-y-1.5">
        <p class="label">{{ today.stats.due }}</p>
        <p class="tnum display text-[1.5rem] leading-none transition-colors group-hover:text-[var(--accent)]">
          {{ dueCount }}<span class="ml-1 text-[0.875rem] text-[var(--ink-faint)]">{{ COUNTER.items }}</span>
        </p>
        <p class="text-[0.8125rem] text-[var(--ink-faint)]">
          {{ dueCount > 0 ? today.stats.dueReady : today.stats.dueEmpty }}
        </p>
      </NuxtLink>

      <div class="col-span-2 min-w-0 space-y-1.5 border-t border-[var(--line)] pt-5 sm:col-span-1 sm:border-t-0 sm:pt-0">
        <p class="label">{{ today.stats.level }}</p>
        <div class="flex flex-wrap items-center gap-2">
          <p class="tnum display text-[1.5rem] leading-none">{{ user?.currentLevel ?? '—' }}</p>
          <span
            v-if="calibrationRemaining > 0"
            class="rounded-full bg-[color-mix(in_oklab,var(--accent)_14%,transparent)] px-2 py-0.5 text-[0.6875rem] font-semibold tracking-[0.04em] text-[var(--accent)]"
            data-testid="calibrating-badge"
          >
            {{ today.calibration.badge }}
          </span>
        </div>
        <p
          v-if="calibrationRemaining > 0"
          class="text-[0.75rem] leading-[1.7] text-[var(--ink-faint)]"
          data-testid="calibrating-progress"
        >
          {{ today.calibration.progress(calibrationRemaining) }}
        </p>
        <NuxtLink
          to="/level"
          class="-my-2.5 inline-flex min-h-11 items-center text-[0.8125rem] text-[var(--ink-faint)] transition-colors hover:text-[var(--accent)]"
        >
          {{ today.stats.retakeLevel }}
        </NuxtLink>
      </div>
    </section>

    <p v-if="roadmap && readyCard" class="mt-8 text-[0.8125rem] leading-[1.75] text-[var(--ink-faint)] sm:mt-10">
      {{ today.streakHint }}
    </p>
  </template>
</template>

