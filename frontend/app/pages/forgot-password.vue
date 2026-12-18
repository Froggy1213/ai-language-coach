<script setup lang="ts">
import type { CombinedError } from '@urql/vue'
import { app, forgotPassword as copy } from '~/constants/strings'

/**
 * Request a password reset link.
 *
 * Always shows the same neutral confirmation notice regardless of whether the
 * email is registered, matching the backend's non-enumerable behaviour.
 */
const RESEND_COOLDOWN_SECONDS = 60

const { forgotPassword } = useAuth()

const email = ref('')
const pending = ref(false)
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

async function submit(): Promise<void> {
  if (pending.value || cooldownSeconds.value > 0) {
    return
  }

  const trimmedEmail = email.value.trim()
  if (!trimmedEmail) {
    return
  }

  pending.value = true
  error.value = null
  sent.value = false

  try {
    await forgotPassword(trimmedEmail)
    sent.value = true
    startCooldown()
  } catch (failure) {
    error.value = graphQLErrorMessageFor(failure as CombinedError, { fallback: copy.error })
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <section class="mx-auto flex min-h-[70dvh] max-w-sm flex-col justify-center space-y-8 py-2">
    <header class="space-y-3">
      <div class="flex items-center gap-2.5">
        <span class="size-1.5 rounded-full bg-[var(--accent)]" />
        <span class="display text-[1.0625rem] tracking-normal">{{ app.name }}</span>
      </div>
      <div class="space-y-1.5">
        <h1 class="display text-[1.75rem] leading-[1.3]">{{ copy.title }}</h1>
        <p class="text-[0.9375rem] leading-[1.75] text-[var(--ink-muted)]">{{ copy.subtitle }}</p>
      </div>
    </header>

    <form class="space-y-4" @submit.prevent="submit">
      <UiField :label="copy.email">
        <input
          v-model="email"
          type="email"
          required
          autocomplete="email"
          inputmode="email"
          autocorrect="off"
          autocapitalize="none"
          spellcheck="false"
          enterkeyhint="send"
          class="field-input"
        >
      </UiField>

      <UiNotice v-if="error" :message="error" />
      <div v-else-if="sent" class="space-y-2">
        <UiNotice :message="copy.sentNotice" tone="success" />
        <p class="text-[0.8125rem] leading-[1.75] text-[var(--ink-muted)]">
          {{ copy.spamHint }}
        </p>
      </div>

      <UiButton
        type="submit"
        variant="primary"
        size="lg"
        block
        :loading="pending"
        :disabled="cooldownSeconds > 0"
      >
        <template v-if="pending">
          {{ copy.pending }}
        </template>
        <template v-else-if="cooldownSeconds > 0">
          {{ copy.resendCooldown(cooldownSeconds) }}
        </template>
        <template v-else>
          {{ copy.submit }}
        </template>
      </UiButton>
    </form>

    <p class="text-[0.875rem] text-[var(--ink-muted)]">
      <NuxtLink to="/login" class="inline-flex min-h-11 items-center text-[var(--accent)] underline-offset-4 hover:underline">
        {{ copy.backToLogin }}
      </NuxtLink>
    </p>
  </section>
</template>
