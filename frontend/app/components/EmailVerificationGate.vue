<script setup lang="ts">
import type { CombinedError } from '@urql/vue'
import { emailVerificationGate as copy } from '~/constants/strings'
import { graphQLErrorMessageFor } from '~/utils/graphql-error'

const RESEND_COOLDOWN_SECONDS = 60

withDefaults(defineProps<{
  context?: 'voice'
  compact?: boolean
}>(), {
  context: 'voice',
  compact: false,
})

const { user, sendEmailVerification, refresh } = useAuth()

const sending = ref(false)
const sent = ref(false)
const rechecking = ref(false)
const stillUnverified = ref(false)
const error = ref<string | null>(null)
const cooldownSeconds = ref(0)
let cooldownTimer: ReturnType<typeof setInterval> | null = null

const contextCopy = computed(() => copy.voice)

function clearCooldownTimer(): void {
  if (cooldownTimer !== null) {
    clearInterval(cooldownTimer)
    cooldownTimer = null
  }
}

function startCooldown(): void {
  clearCooldownTimer()
  cooldownSeconds.value = RESEND_COOLDOWN_SECONDS
  cooldownTimer = setInterval(() => {
    if (cooldownSeconds.value <= 1) {
      cooldownSeconds.value = 0
      clearCooldownTimer()
      return
    }
    cooldownSeconds.value -= 1
  }, 1000)
}

onUnmounted(() => {
  clearCooldownTimer()
})

watch(
  () => [user.value?.email, user.value?.emailVerifiedAt],
  () => {
    sent.value = false
    stillUnverified.value = false
    error.value = null
    cooldownSeconds.value = 0
    clearCooldownTimer()
  },
)

async function handleResend(): Promise<void> {
  if (sending.value || cooldownSeconds.value > 0) {
    return
  }

  sending.value = true
  error.value = null
  sent.value = false
  stillUnverified.value = false

  try {
    await sendEmailVerification()
    sent.value = true
    startCooldown()
  } catch (failure) {
    error.value = graphQLErrorMessageFor(failure as CombinedError, {
      fallback: copy.resendError,
    })
  } finally {
    sending.value = false
  }
}

async function handleRecheck(): Promise<void> {
  if (rechecking.value) {
    return
  }

  rechecking.value = true
  error.value = null
  stillUnverified.value = false

  try {
    await refresh()
    if (user.value && !user.value.emailVerifiedAt) {
      stillUnverified.value = true
    }
  } catch (failure) {
    error.value = graphQLErrorMessageFor(failure as CombinedError, {
      fallback: copy.recheckError,
    })
  } finally {
    rechecking.value = false
  }
}
</script>

<template>
  <section
    v-if="user && !user.emailVerifiedAt"
    role="region"
    :aria-label="contextCopy.title"
    data-testid="email-verification-gate"
    class="rounded-3xl border border-[color-mix(in_oklab,var(--color-amber-bright)_32%,var(--line))] bg-[var(--surface)]"
    :class="compact ? 'space-y-4 p-4 sm:p-5' : 'space-y-5 p-5 sm:p-6'"
  >
    <div class="space-y-2.5">
      <span class="inline-flex items-center gap-1.5 rounded-full border border-[color-mix(in_oklab,var(--color-amber-bright)_36%,transparent)] bg-[color-mix(in_oklab,var(--color-amber-bright)_12%,transparent)] px-2.5 py-0.5 text-[0.75rem] font-medium text-[var(--color-amber-bright)] [.theme-light_&]:text-[oklch(0.52_0.14_70)]">
        <span aria-hidden="true" class="size-1.5 rounded-full bg-[var(--color-amber-bright)]" />
        {{ copy.badge }}
      </span>

      <h2
        class="display leading-snug"
        :class="compact ? 'text-[1.0625rem]' : 'text-[1.25rem]'"
      >
        {{ contextCopy.title }}
      </h2>

      <p class="text-[0.9375rem] leading-[1.8] text-[var(--ink-muted)]">
        {{ contextCopy.description }}
      </p>
    </div>

    <div class="rounded-2xl border border-[var(--line)] bg-[var(--surface-sunken)] px-4 py-3">
      <p class="text-[0.75rem] text-[var(--ink-faint)]">{{ copy.emailLabel }}</p>
      <p class="mt-0.5 break-all text-[0.9375rem] font-medium text-[var(--ink)]" data-testid="email-verification-gate-email">
        {{ user.email }}
      </p>
    </div>

    <UiNotice v-if="error" :message="error" />
    <UiNotice v-else-if="sent" :message="copy.resent" tone="success" />
    <UiNotice v-else-if="stillUnverified" :message="copy.stillUnverified" tone="info" />

    <div class="flex flex-wrap items-center gap-3">
      <UiButton
        type="button"
        variant="primary"
        :size="compact ? 'md' : 'lg'"
        :loading="sending"
        :disabled="cooldownSeconds > 0"
        data-testid="email-verification-gate-resend"
        @click="handleResend"
      >
        <template v-if="sending">
          {{ copy.resending }}
        </template>
        <template v-else-if="cooldownSeconds > 0">
          {{ copy.resendCooldown(cooldownSeconds) }}
        </template>
        <template v-else>
          {{ copy.resend }}
        </template>
      </UiButton>

      <UiButton
        type="button"
        variant="quiet"
        :size="compact ? 'md' : 'lg'"
        :loading="rechecking"
        data-testid="email-verification-gate-recheck"
        @click="handleRecheck"
      >
        {{ rechecking ? copy.rechecking : copy.recheck }}
      </UiButton>

      <NuxtLink
        to="/settings/account"
        class="inline-flex min-h-11 items-center text-[0.875rem] text-[var(--accent)] underline-offset-4 hover:underline"
        data-testid="email-verification-gate-account-link"
      >
        {{ copy.toAccountSettings }}
      </NuxtLink>
    </div>
  </section>
</template>
