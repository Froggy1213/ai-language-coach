<script setup lang="ts">
import type { CombinedError } from '@urql/vue'
import { app, login as copy } from '~/constants/strings'

/**
 * Sign in.
 *
 * The shell drops away here — no tab bar, no page header — because there is
 * nothing else to do on this screen but the form.
 */
const { login } = useAuth()
const route = useRoute()

const resetSucceeded = computed(() => route.query.reset === 'success')

const email = ref('')
const password = ref('')
const error = ref<string | null>(null)
const pending = ref(false)

async function submit(): Promise<void> {
  pending.value = true
  error.value = null

  try {
    await login(email.value, password.value)
    await navigateTo('/')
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

    <UiNotice v-if="resetSucceeded" :message="copy.resetSuccess" tone="success" />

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
          enterkeyhint="next"
          class="field-input"
        >
      </UiField>

      <div class="space-y-1">
        <UiField :label="copy.password">
          <input
            v-model="password"
            type="password"
            required
            autocomplete="current-password"
            enterkeyhint="done"
            class="field-input"
          >
        </UiField>

        <div class="flex justify-end">
          <NuxtLink
            to="/forgot-password"
            class="inline-flex min-h-11 items-center text-[0.8125rem] text-[var(--ink-muted)] underline-offset-4 transition-colors hover:text-[var(--accent)] hover:underline"
          >
            {{ copy.forgotPassword }}
          </NuxtLink>
        </div>
      </div>

      <UiNotice :message="error" />

      <UiButton type="submit" variant="primary" size="lg" block :loading="pending">
        {{ pending ? copy.pending : copy.submit }}
      </UiButton>
    </form>

    <p class="flex flex-wrap items-center gap-x-1.5 text-[0.875rem] text-[var(--ink-muted)]">
      <span>{{ copy.noAccount }}</span>
      <NuxtLink to="/register" class="inline-flex min-h-11 items-center text-[var(--accent)] underline-offset-4 hover:underline">
        {{ copy.toRegister }}
      </NuxtLink>
    </p>
  </section>
</template>
