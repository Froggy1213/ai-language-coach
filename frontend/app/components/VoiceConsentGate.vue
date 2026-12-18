<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { voiceConsent as copy } from '~/constants/strings'

/**
 * The explicit consent dialog before the first voice session.
 *
 * Uses the native `<dialog>` top layer (`showModal()`) for focus trapping,
 * inert background, Escape / mobile back-gesture dismissal, and scroll
 * containment without mutating root overflow.
 */
const emit = defineEmits<{ confirmed: []; cancelled: [] }>()

const { submitting, error, giveConsent } = useVoiceConsent()
const accepted = ref(false)
const dialogEl = ref<HTMLDialogElement | null>(null)

let cleanupBackdropFallback: (() => void) | undefined

async function handleConfirm(): Promise<void> {
  if (!accepted.value) {
    return
  }

  if (await giveConsent()) {
    emit('confirmed')
  }
}

function handleCancel(): void {
  if (!submitting.value) {
    emit('cancelled')
  }
}

function handleClose(): void {
  if (!submitting.value) {
    emit('cancelled')
  }
}

onMounted(() => {
  const dialog = dialogEl.value
  if (!dialog) {
    return
  }

  if (!dialog.open) {
    dialog.showModal()
  }

  // Fallback for browsers without native `closedby="any"` (e.g. Safari).
  if (!('closedBy' in HTMLDialogElement.prototype)) {
    const isOutside = (event: PointerEvent): boolean => {
      const rect = dialog.getBoundingClientRect()
      return (
        event.clientX < rect.left
        || event.clientX > rect.right
        || event.clientY < rect.top
        || event.clientY > rect.bottom
      )
    }

    let pressedOutside = false
    const onPointerDown = (event: PointerEvent): void => {
      pressedOutside = isOutside(event)
    }
    const onPointerUp = (event: PointerEvent): void => {
      if (pressedOutside && isOutside(event) && !submitting.value) {
        emit('cancelled')
      }
      pressedOutside = false
    }

    dialog.addEventListener('pointerdown', onPointerDown)
    dialog.addEventListener('pointerup', onPointerUp)
    cleanupBackdropFallback = () => {
      dialog.removeEventListener('pointerdown', onPointerDown)
      dialog.removeEventListener('pointerup', onPointerUp)
    }
  }
})

onBeforeUnmount(() => {
  cleanupBackdropFallback?.()
  if (dialogEl.value?.open) {
    dialogEl.value.close()
  }
})
</script>

<template>
  <dialog
    ref="dialogEl"
    closedby="any"
    aria-labelledby="voice-consent-title"
    class="voice-consent-dialog m-auto mt-auto mb-[max(1rem,env(safe-area-inset-bottom))] max-h-[calc(100dvh-2rem-env(safe-area-inset-top)-env(safe-area-inset-bottom))] w-[calc(100%-2rem)] max-w-md overflow-y-auto rounded-3xl border border-[var(--line)] bg-[var(--canvas)] p-5 text-[var(--ink)] shadow-2xl sm:my-auto sm:p-6"
    @cancel.prevent="handleCancel"
    @close="handleClose"
  >
    <div class="space-y-5">
      <h2 id="voice-consent-title" class="display text-[1.25rem] leading-snug">
        {{ copy.title }}
      </h2>

      <p class="text-[0.9375rem] leading-[1.8] text-[var(--ink-muted)]">{{ copy.intro }}</p>

      <ul class="space-y-2.5">
        <li
          v-for="point in copy.points"
          :key="point"
          class="flex gap-3 text-[0.9375rem] leading-[1.8] text-[var(--ink-muted)]"
        >
          <span class="mt-2.5 size-1 shrink-0 rounded-full bg-[var(--ink-faint)]" aria-hidden="true" />
          <span>{{ point }}</span>
        </li>
      </ul>

      <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-xl py-1.5 text-[0.9375rem] leading-[1.7]">
        <input
          v-model="accepted"
          type="checkbox"
          class="size-5 shrink-0 accent-[var(--accent)]"
        >
        <span>{{ copy.label }}</span>
      </label>

      <UiNotice v-if="error" :message="error" />

      <div class="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
        <UiButton variant="ghost" class="w-full sm:w-auto" @click="handleCancel">
          {{ copy.cancel }}
        </UiButton>
        <UiButton
          variant="primary"
          :disabled="!accepted"
          :loading="submitting"
          class="w-full sm:w-auto"
          @click="handleConfirm"
        >
          {{ copy.cta }}
        </UiButton>
      </div>
    </div>
  </dialog>
</template>

<style scoped>
.voice-consent-dialog:modal {
  overscroll-behavior: contain;
}

.voice-consent-dialog::backdrop {
  background: oklch(0.12 0.012 265 / 0.65);
  backdrop-filter: blur(4px);
  overflow: hidden;
  overscroll-behavior: contain;
}
</style>
