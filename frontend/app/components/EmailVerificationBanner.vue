<script setup lang="ts">
import type { CombinedError } from '@urql/vue'
import { emailVerificationBanner as copy } from '~/constants/strings'
import { graphQLErrorMessageFor } from '~/utils/graphql-error'

const DISMISS_STORAGE_KEY = 'kirie:email-verification-banner-dismissed'
const RESEND_COOLDOWN_SECONDS = 60

const { user, sendEmailVerification } = useAuth()

const dismissed = useState<boolean>('email-verification-banner:dismissed', () => {
  if (!import.meta.client) {
    return false
  }
  try {
    return window.sessionStorage.getItem(DISMISS_STORAGE_KEY) === '1'
  } catch {
    return false
  }
})

const sending = ref(false)
const sent = ref(false)
const error = ref<string | null>(null)
const cooldownSeconds = ref(0)
let cooldownTimer: ReturnType<typeof setInterval> | null = null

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
    error.value = null
    cooldownSeconds.value = 0
    clearCooldownTimer()
  },
)

function dismiss(): void {
  dismissed.value = true
  if (import.meta.client) {
    try {
      window.sessionStorage.setItem(DISMISS_STORAGE_KEY, '1')
    } catch {
      // Ignore storage quota / privacy mode errors.
    }
  }
}

async function handleResend(): Promise<void> {
  if (sending.value || cooldownSeconds.value > 0) {
    return
  }

  sending.value = true
  error.value = null
  sent.value = false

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
</script>

<template>
  <aside
    v-if="user && !user.emailVerifiedAt && !dismissed"
    role="status"
    data-testid="email-verification-banner"
    class="rounded-2xl border border-[color-mix(in_oklab,var(--color-amber-bright)_32%,var(--line))] bg-[var(--surface)] px-4 py-3.5"
  >
    <div class="flex items-start justify-between gap-2 sm:gap-3">
      <div class="min-w-0 flex-1 space-y-2.5">
        <div class="flex flex-wrap items-center gap-2">
          <span class="inline-flex shrink-0 items-center gap-1.5 rounded-full border border-[color-mix(in_oklab,var(--color-amber-bright)_36%,transparent)] bg-[color-mix(in_oklab,var(--color-amber-bright)_12%,transparent)] px-2.5 py-0.5 text-[0.75rem] font-medium text-[var(--color-amber-bright)] [.theme-light_&]:text-[oklch(0.52_0.14_70)]">
            <span aria-hidden="true" class="size-1.5 rounded-full bg-[var(--color-amber-bright)]" />
            {{ copy.badge }}
          </span>
          <p class="min-w-0 max-w-full text-[0.875rem] leading-[1.75] break-words text-[var(--ink)]">
            {{ copy.message(user.email) }}
          </p>
        </div>

        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
          <UiButton
            type="button"
            variant="quiet"
            size="sm"
            :loading="sending"
            :disabled="cooldownSeconds > 0"
            data-testid="email-verification-banner-resend"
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

          <NuxtLink
            to="/settings/account"
            class="inline-flex min-h-11 items-center text-[0.8125rem] text-[var(--accent)] underline-offset-4 hover:underline"
          >
            {{ copy.toAccountSettings }}
          </NuxtLink>
        </div>

        <UiNotice v-if="error" :message="error" />
        <UiNotice v-else-if="sent" :message="copy.resent" tone="success" />
      </div>

      <button
        type="button"
        class="-mt-1.5 -mr-2 grid size-11 shrink-0 place-items-center rounded-full text-[var(--ink-faint)] transition hover:bg-[var(--surface-strong)] hover:text-[var(--ink)]"
        :aria-label="copy.dismissLabel"
        data-testid="email-verification-banner-dismiss"
        @click="dismiss"
      >
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="size-4" aria-hidden="true">
          <path stroke-linecap="round" d="M5 5l10 10M15 5L5 15" />
        </svg>
      </button>
    </div>
  </aside>
</template>
