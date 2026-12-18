<script setup lang="ts">
import { useMutation } from '@urql/vue'
import { level as copy } from '~/constants/strings'
import {
  FINISH_VOICE_SESSION_MUTATION,
  SELECT_INITIAL_LEVEL_MUTATION,
} from '~/graphql/documents'
import { formatClock } from '~/utils/format'
import { graphQLErrorMessageFor } from '~/utils/graphql-error'
import type { Assessment, CefrLevel, LevelSource } from '~/types/graphql'
import type { LatestAssessment } from '~/types/view-models'

/**
 * レベル判定 — the CEFR placement flow.
 *
 * Primary path: a 2-minute adaptive voice interview with Kirie over LiveKit.
 * Secondary path: 1-click fast-start (self-selected CEFR A1–C1 or skip to A1),
 * which is later refined automatically by continuous calibration.
 * Fallback path: 1-minute monologue recording when the voice fleet is busy or
 * unreachable.
 */
const { user, refresh } = useAuth()
const emailUnverified = computed(() => Boolean(user.value && !user.value.emailVerifiedAt))
const { submit, onReady } = useAssessment()
const {
  giveConsent,
  submitting: consentSubmitting,
  error: consentError,
} = useVoiceConsent()

type Stage =
  | 'consent'
  | 'ready'
  | 'interview'
  | 'monologue'
  | 'recording'
  | 'uploading'
  | 'waiting'
  | 'done'

const stage = ref<Stage>(user.value?.voiceConsentAt ? 'ready' : 'consent')
const consented = ref(false)
const error = ref<string | null>(null)
const waitingFailed = ref(false)
const { elapsed, start: startTimer, stop: stopTimer, reset: resetTimer } = useElapsedTimer()
const assessedLevel = ref<string | null>(null)
const starting = ref(false)
const stopping = ref(false)

const fastStartMutation = useMutation(SELECT_INITIAL_LEVEL_MUTATION)
const fastStarting = ref(false)
const fastStartError = ref<string | null>(null)

const audioElement = ref<HTMLAudioElement | null>(null)
const finishPending = ref(false)
const finishVoiceMutation = useMutation(FINISH_VOICE_SESSION_MUTATION)

const {
  status: voiceStatus,
  error: voiceError,
  sessionId,
  agentPresent,
  elapsedSeconds,
  orbState,
  energy,
  start: startConversation,
  leave: leaveConversation,
  reset: resetConversation,
} = useConversation({ audioElement })

/**
 * The clarity block for the assessment that was just analysed.
 *
 * Taken from the subscription payload rather than from `refresh()`: the push
 * arrives with the result already in hand, and `me` is fetched for the new level
 * only. After a reload the same block is read back from `latestAssessment`, so
 * the section survives a page change instead of vanishing with the socket.
 */
const pronunciation = ref<LatestAssessment['pronunciation']>(null)
const storedPronunciation = computed(() => user.value?.latestAssessment?.pronunciation ?? null)
const hasSubmittedNew = ref(false)
const pendingAssessmentId = ref<string | null>(null)
const previousAssessmentId = ref<string | null>(null)
const displayedPronunciation = computed(() =>
  hasSubmittedNew.value ? pronunciation.value : (pronunciation.value ?? storedPronunciation.value),
)

let aborted = false
let recorder: MediaRecorder | null = null
let stream: MediaStream | null = null
let chunks: Blob[] = []
let stopListening: (() => void) | null = null

const elapsedLabel = computed(() => formatClock(elapsed.value))

watch(
  () => user.value?.voiceConsentAt,
  (consentAt) => {
    if (consentAt && stage.value === 'consent') {
      stage.value = 'ready'
    }
  },
)

watch(voiceStatus, (next) => {
  if (aborted) {
    return
  }

  // When the agent finishes the 2-minute interview and closes the room (or the
  // learner taps Finish), move to waiting unless assessmentReady already landed.
  if (stage.value === 'interview' && next === 'ended') {
    stage.value = 'waiting'
  }
})

/**
 * The checkbox is the learner's decision; recording it server-side is what
 * makes `voice_consent_at` evidence of that decision rather than of the first
 * upload. `requestVoiceToken` and `submitAssessment` refuse without it.
 */
async function acceptConsent(): Promise<void> {
  if (await giveConsent()) {
    stage.value = 'ready'
  }
}

async function subscribeForAssessment(priorAssessmentId: string | null): Promise<boolean> {
  const currentUser = user.value
  if (!currentUser) {
    error.value = copy.sessionExpired
    return false
  }

  previousAssessmentId.value = priorAssessmentId
  stopListening?.()
  stopListening = null

  stopListening = await onReady(
    currentUser.id,
    (assessment: Assessment) => {
      if (aborted) {
        return
      }

      if (pendingAssessmentId.value && assessment.id !== pendingAssessmentId.value) {
        return
      }

      if (!pendingAssessmentId.value && previousAssessmentId.value && assessment.id === previousAssessmentId.value) {
        return
      }

      if (stage.value === 'interview') {
        void leaveConversation()
      }

      applyAssessmentResult(assessment)
    },
    {
      onReconnect: () => checkNow(),
    },
  )

  return !aborted
}

async function startInterview(): Promise<void> {
  if (emailUnverified.value) {
    return
  }

  if (!user.value?.voiceConsentAt) {
    stage.value = 'consent'
    return
  }

  error.value = null
  waitingFailed.value = false
  hasSubmittedNew.value = true
  pendingAssessmentId.value = null
  pronunciation.value = null

  const previousAssessmentId = user.value.latestAssessment?.id ?? null

  try {
    const subscribed = await subscribeForAssessment(previousAssessmentId)
    if (!subscribed || aborted) {
      return
    }
  } catch (failure) {
    error.value = graphQLErrorMessageFor(failure, { fallback: copy.sendFailed })
    return
  }

  stage.value = 'interview'
  await startConversation({ assessment: true })
}

async function finishInterview(): Promise<void> {
  if (finishPending.value) {
    return
  }

  finishPending.value = true
  const finishingSessionId = sessionId.value

  try {
    if (finishingSessionId) {
      try {
        await finishVoiceMutation.executeMutation({ id: finishingSessionId })
      } catch {
        // Best effort: the LiveKit webhook / agent completion endpoint is the backstop.
      }
    }

    await leaveConversation()

    if (!aborted && stage.value === 'interview') {
      stage.value = 'waiting'
    }
  } finally {
    finishPending.value = false
  }
}

async function switchToMonologue(): Promise<void> {
  error.value = null
  stopListening?.()
  stopListening = null
  await resetConversation()
  stage.value = 'monologue'
}

async function backToReady(): Promise<void> {
  error.value = null
  fastStartError.value = null
  stopListening?.()
  stopListening = null
  await resetConversation()
  stage.value = 'ready'
}

async function fastStart(levelCode: CefrLevel, source: LevelSource): Promise<void> {
  if (fastStarting.value) {
    return
  }

  fastStarting.value = true
  fastStartError.value = null

  try {
    const result = await fastStartMutation.executeMutation({
      level: levelCode,
      source,
    })

    if (result.error) {
      fastStartError.value = graphQLErrorMessageFor(result.error, {
        fallback: copy.fastStartError,
      })
      return
    }

    await refresh()
    await navigateTo('/roadmap')
  } catch (failure) {
    fastStartError.value = graphQLErrorMessageFor(failure, {
      fallback: copy.fastStartError,
    })
  } finally {
    fastStarting.value = false
  }
}

function startRecording(): void {
  if (starting.value || stage.value !== 'monologue') {
    return
  }

  void beginRecording()
}

function onRecorderStop(): void {
  void finishRecording()
}

async function beginRecording(): Promise<void> {
  if (starting.value || stage.value !== 'monologue') {
    return
  }

  starting.value = true
  stopping.value = false
  error.value = null

  try {
    stream = await navigator.mediaDevices.getUserMedia({ audio: true })
  } catch {
    starting.value = false
    error.value = copy.micDenied
    return
  }

  if (aborted) {
    stream.getTracks().forEach((track) => track.stop())
    stream = null
    starting.value = false
    return
  }

  // Chrome and Firefox record webm/opus, Safari records mp4; the API accepts
  // both, and the codec parameter is stripped before it is signed.
  try {
    const mimeType = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4']
      .find((type) => MediaRecorder.isTypeSupported(type)) ?? ''

    recorder = new MediaRecorder(stream, mimeType ? { mimeType } : undefined)
  } catch {
    stream.getTracks().forEach((track) => track.stop())
    stream = null
    starting.value = false
    error.value = copy.recorderFailed
    return
  }

  chunks = []

  recorder.addEventListener('dataavailable', (event) => {
    if (event.data.size > 0) {
      chunks.push(event.data)
    }
  })
  recorder.addEventListener('stop', onRecorderStop)

  recorder.start()
  resetTimer()
  startTimer()
  stage.value = 'recording'
  starting.value = false
}

function stopRecording(): void {
  if (stopping.value) {
    return
  }

  if (recorder && recorder.state === 'recording') {
    stopping.value = true
    recorder.stop()
  }
}

async function finishRecording(): Promise<void> {
  if (aborted) {
    return
  }

  stopTimer()
  stream?.getTracks().forEach((track) => track.stop())
  stream = null

  const contentType = (recorder?.mimeType || 'audio/webm').split(';')[0] ?? 'audio/webm'
  const recording = new Blob(chunks, { type: contentType })

  recorder = null
  chunks = []
  stopping.value = false

  if (recording.size === 0) {
    error.value = copy.emptyRecording
    stage.value = 'monologue'

    return
  }

  await upload(recording, contentType)
}

function applyAssessmentResult(assessment: Pick<Assessment, 'status' | 'cefrLevel' | 'pronunciation'>): void {
  if (assessment.status === 'failed') {
    waitingFailed.value = true
    stopListening?.()
    stopListening = null
    return
  }

  assessedLevel.value = assessment.cefrLevel ?? null
  pronunciation.value = assessment.pronunciation ?? null
  stage.value = 'done'
  stopListening?.()
  stopListening = null
  void refresh()
}

async function upload(recording: Blob, contentType: string): Promise<void> {
  if (aborted) {
    return
  }

  stage.value = 'uploading'
  hasSubmittedNew.value = true
  pendingAssessmentId.value = null
  error.value = null
  waitingFailed.value = false
  // A re-recording replaces the previous result: leaving the old words on screen
  // would attribute the last attempt's evidence to this one.
  pronunciation.value = null

  try {
    const currentUser = user.value

    if (!currentUser) {
      throw new Error(copy.sessionExpired)
    }

    const previousAssessmentId = currentUser.latestAssessment?.id ?? null

    // Subscribe first: the analysis can finish before the mutation's response is
    // even rendered.
    const subscribed = await subscribeForAssessment(previousAssessmentId)
    if (!subscribed || aborted) {
      stopListening?.()
      stopListening = null
      return
    }

    const created = await submit(recording, contentType)
    pendingAssessmentId.value = created.id

    if (aborted) {
      return
    }

    if (created.status === 'done' || created.status === 'failed') {
      applyAssessmentResult(created)
      return
    }

    if (stage.value === 'uploading') {
      stage.value = 'waiting'
    }
  } catch (failure) {
    stopListening?.()
    stopListening = null

    if (aborted) {
      return
    }

    error.value = graphQLErrorMessageFor(failure, {
      messages: {
        'An assessment is already being processed.': copy.alreadyProcessing,
      },
      fallback: copy.sendFailed,
    })
    stage.value = 'monologue'
  }
}

/** Manual fallback: the socket may be down, but the level may already be saved. */
async function checkNow(): Promise<boolean> {
  await refresh()

  const latest = user.value?.latestAssessment
  if (!latest) {
    return false
  }

  if (pendingAssessmentId.value && latest.id !== pendingAssessmentId.value) {
    return false
  }

  if (!pendingAssessmentId.value && previousAssessmentId.value && latest.id === previousAssessmentId.value) {
    return false
  }

  if (latest.status === 'failed') {
    waitingFailed.value = true
    stopListening?.()
    stopListening = null
    return true
  }

  if (latest.status === 'done' && (latest.cefrLevel || user.value?.currentLevel)) {
    if (stage.value === 'interview') {
      void leaveConversation()
    }
    pronunciation.value = latest.pronunciation ?? null
    assessedLevel.value = latest.cefrLevel ?? user.value?.currentLevel ?? null
    stage.value = 'done'
    stopListening?.()
    stopListening = null
    return true
  }

  return false
}

onBeforeUnmount(() => {
  aborted = true
  stopTimer()
  stopListening?.()
  stopListening = null
  void leaveConversation()

  if (recorder) {
    recorder.removeEventListener('stop', onRecorderStop)

    if (recorder.state !== 'inactive') {
      try {
        recorder.stop()
      } catch {
        // Already stopped.
      }
    }

    recorder = null
  }

  if (stream) {
    stream.getTracks().forEach((track) => track.stop())
    stream = null
  }

  chunks = []
})

const steps = copy.steps

const activeStep = computed(() => {
  if (stage.value === 'consent') {
    return 0
  }

  if (
    stage.value === 'ready'
    || stage.value === 'interview'
    || stage.value === 'monologue'
    || stage.value === 'recording'
  ) {
    return 1
  }

  return 2
})
</script>

<template>
  <section class="mx-auto max-w-xl space-y-6 sm:space-y-8">
    <PageHeader :title="copy.title" :lead="copy.subtitle" />

    <!-- Progress as three marks, not a percentage: the learner only needs to know
         how many decisions are left. -->
    <ol class="flex flex-wrap items-center gap-x-2 gap-y-1.5 text-[0.75rem]">
      <template v-for="(step, index) in steps" :key="step">
        <li
          class="flex items-center gap-2 whitespace-nowrap transition-colors"
          :class="index <= activeStep ? 'text-[var(--ink-muted)]' : 'text-[var(--ink-faint)]'"
          :aria-current="index === activeStep ? 'step' : undefined"
        >
          <span
            class="size-1.5 shrink-0 rounded-full transition-colors"
            :class="index <= activeStep ? 'bg-[var(--accent)]' : 'bg-[var(--line-strong)]'"
            aria-hidden="true"
          />
          {{ step }}
        </li>
        <li
          v-if="index < steps.length - 1"
          class="h-px w-3 shrink-0 sm:w-4"
          :class="index < activeStep
            ? 'bg-[color-mix(in_oklab,var(--accent)_40%,transparent)]'
            : 'bg-[var(--line)]'"
          aria-hidden="true"
        />
      </template>
    </ol>

    <UiNotice v-if="error" class="break-words" :message="error" />

    <!-- 1. Consent. A real gate, written as three plain statements. -->
    <div v-if="stage === 'consent'" class="space-y-5 rounded-3xl border border-[var(--line)] bg-[var(--surface)] p-5 sm:p-6">
      <h2 class="text-[1rem] font-medium">{{ copy.consentTitle }}</h2>

      <ul class="space-y-2.5">
        <li
          v-for="point in copy.consentPoints"
          :key="point"
          class="flex gap-3 text-[0.9375rem] leading-[1.8] text-[var(--ink-muted)]"
        >
          <span class="mt-2.5 size-1 shrink-0 rounded-full bg-[var(--ink-faint)]" aria-hidden="true" />
          <span class="min-w-0 flex-1 break-words">{{ point }}</span>
        </li>
      </ul>

      <label class="flex min-h-11 cursor-pointer items-start gap-3 py-1 text-[0.9375rem] leading-[1.7]">
        <input
          v-model="consented"
          type="checkbox"
          class="mt-0.5 size-5 shrink-0 accent-[var(--accent)]"
        >
        <span class="min-w-0 flex-1 break-words">{{ copy.consentLabel }}</span>
      </label>

      <UiNotice v-if="consentError" class="break-words" :message="consentError" />

      <UiButton
        variant="primary"
        size="lg"
        class="w-full whitespace-normal! text-center sm:w-auto"
        :disabled="!consented"
        :loading="consentSubmitting"
        @click="acceptConsent"
      >
        {{ copy.consentCta }}
      </UiButton>
    </div>

    <!-- 2. Ready: primary 2-min adaptive interview + secondary fast-start. -->
    <div v-else-if="stage === 'ready'" class="space-y-6">
      <EmailVerificationGate v-if="emailUnverified" context="voice" />

      <article v-else class="space-y-5 rounded-3xl border border-[var(--line)] bg-[var(--surface)] p-5 sm:p-6">
        <div class="space-y-2">
          <h2 class="text-[1.0625rem] font-medium">{{ copy.interviewTitle }}</h2>
          <p class="break-words text-[0.9375rem] leading-[1.8] text-[var(--ink-muted)]">{{ copy.interviewBody }}</p>
          <p class="break-words text-[0.8125rem] text-[var(--ink-faint)]">{{ copy.interviewHint }}</p>
        </div>

        <div class="flex flex-col gap-2.5 sm:flex-row sm:flex-wrap sm:items-center sm:gap-3">
          <UiButton
            variant="primary"
            size="lg"
            class="w-full whitespace-normal! text-center sm:w-auto"
            data-testid="start-interview-button"
            @click="startInterview"
          >
            {{ copy.interviewStart }}
          </UiButton>
          <UiButton
            variant="ghost"
            size="lg"
            class="w-full whitespace-normal! text-center sm:w-auto"
            data-testid="switch-monologue-button"
            @click="switchToMonologue"
          >
            {{ copy.interviewUseMonologue }}
          </UiButton>
        </div>
      </article>

      <article class="space-y-4 rounded-3xl border border-[var(--line)] bg-[var(--surface)] p-5 sm:p-6">
        <div class="space-y-1.5">
          <h2 class="text-[1rem] font-medium">{{ copy.fastStartTitle }}</h2>
          <p class="break-words text-[0.875rem] leading-[1.7] text-[var(--ink-muted)]">{{ copy.fastStartBody }}</p>
        </div>

        <UiNotice v-if="fastStartError" class="break-words" :message="fastStartError" />

        <div class="grid gap-2.5 sm:grid-cols-2">
          <button
            v-for="opt in copy.cefrOptions"
            :key="opt.code"
            type="button"
            :disabled="fastStarting"
            :data-testid="`fast-start-${opt.code}`"
            class="flex min-h-12 w-full min-w-0 cursor-pointer items-center gap-3 rounded-2xl border border-[var(--line)] bg-[var(--surface-sunken)] px-4 py-3 text-left transition-[border-color,transform] hover:border-[var(--accent)] active:scale-[0.99] disabled:cursor-not-allowed disabled:opacity-50"
            @click="fastStart(opt.code, 'self_selected')"
          >
            <span class="tnum display shrink-0 text-[1.125rem] font-semibold text-[var(--accent)]">{{ opt.label }}</span>
            <span class="min-w-0 flex-1 break-words text-[0.875rem] leading-snug text-[var(--ink-muted)]">{{ opt.desc }}</span>
          </button>
        </div>

        <div class="pt-1">
          <UiButton
            variant="quiet"
            size="md"
            class="w-full whitespace-normal! text-center sm:w-auto"
            :loading="fastStarting"
            data-testid="fast-start-skip"
            @click="fastStart('A1', 'skipped')"
          >
            {{ fastStarting ? copy.fastStartSubmitting : copy.fastStartSkip }}
          </UiButton>
        </div>
      </article>
    </div>

    <!-- 2a. Live 2-minute adaptive voice interview. -->
    <div v-else-if="stage === 'interview'" class="space-y-6">
      <EmailVerificationGate v-if="emailUnverified" context="voice" />

      <div v-else class="rounded-3xl border border-[var(--line)] bg-[var(--surface)] p-4 sm:p-6">
        <p class="mb-4 break-words text-center text-[0.8125rem] text-[var(--ink-faint)]">{{ copy.interviewHint }}</p>
        <ConversationStage
          :state="orbState"
          :energy="energy"
          :status="voiceStatus"
          :elapsed-seconds="elapsedSeconds"
          :agent-present="agentPresent"
          :error="voiceError"
          :finishing="finishPending"
          :start-label="copy.interviewStart"
          @start="startInterview"
          @finish="finishInterview"
        />
      </div>

      <!-- Fallback when the voice fleet is busy or unreachable. -->
      <div
        v-if="voiceStatus === 'error'"
        class="space-y-4 rounded-3xl border border-[var(--line)] bg-[var(--surface)] p-5 sm:p-6"
      >
        <div class="space-y-1">
          <h2 class="text-[1rem] font-medium">{{ copy.interviewFallbackTitle }}</h2>
          <p class="break-words text-[0.875rem] leading-[1.7] text-[var(--ink-muted)]">{{ copy.interviewFallbackBody }}</p>
        </div>

        <div class="flex flex-col gap-2.5 sm:flex-row sm:flex-wrap sm:items-center sm:gap-3">
          <UiButton variant="primary" size="md" class="w-full whitespace-normal! text-center sm:w-auto" @click="switchToMonologue">
            {{ copy.interviewUseMonologue }}
          </UiButton>
          <UiButton variant="quiet" size="md" class="w-full whitespace-normal! text-center sm:w-auto" @click="backToReady">
            {{ copy.fastStartTitle }}
          </UiButton>
        </div>
      </div>

      <audio ref="audioElement" class="sr-only" autoplay playsinline />
    </div>

    <!-- 2b. Fallback: Ready to record monologue. -->
    <div v-else-if="stage === 'monologue'" class="space-y-5 rounded-3xl border border-[var(--line)] bg-[var(--surface)] p-5 sm:p-6">
      <h2 class="text-[1rem] font-medium">{{ copy.readyTitle }}</h2>
      <p class="break-words text-[0.9375rem] leading-[1.8] text-[var(--ink-muted)]">{{ copy.readyBody }}</p>
      <div class="flex flex-col gap-2.5 sm:flex-row sm:flex-wrap sm:items-center sm:gap-3">
        <UiButton variant="primary" size="lg" class="w-full whitespace-normal! text-center sm:w-auto" :loading="starting" @click="startRecording">
          {{ copy.start }}
        </UiButton>
        <UiButton variant="ghost" size="lg" class="w-full whitespace-normal! text-center sm:w-auto" @click="backToReady">
          {{ copy.interviewBackToChat }}
        </UiButton>
      </div>
    </div>

    <!-- 2c. Recording monologue. The timer is the only thing on screen that moves. -->
    <div v-else-if="stage === 'recording'" class="space-y-5 rounded-3xl border border-[var(--accent-dim)] bg-[var(--surface)] p-5 sm:p-6">
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <div class="flex min-w-0 items-center gap-3">
          <span class="size-2 shrink-0 animate-pulse rounded-full bg-[var(--color-clay-400)]" aria-hidden="true" />
          <span class="text-[1rem] font-medium">{{ copy.recording }}</span>
        </div>
        <span class="tnum ml-auto font-mono text-[1.125rem] text-[var(--ink-muted)]">{{ elapsedLabel }}</span>
      </div>
      <p class="break-words text-[0.9375rem] leading-[1.8] text-[var(--ink-muted)]">{{ copy.recordingBody }}</p>
      <UiButton variant="quiet" size="lg" class="w-full whitespace-normal! text-center sm:w-auto" :loading="stopping" @click="stopRecording">
        {{ copy.stop }}
      </UiButton>
    </div>

    <div v-else-if="stage === 'uploading'" class="flex items-center gap-3 text-[0.9375rem] text-[var(--ink-muted)]">
      <UiSpinner />
      <span class="min-w-0 flex-1 break-words">{{ copy.uploading }}</span>
    </div>

    <!-- 3. Waiting for the analysis. -->
    <div v-else-if="stage === 'waiting'" class="space-y-5 rounded-3xl border border-[var(--line)] bg-[var(--surface)] p-5 sm:p-6">
      <template v-if="!waitingFailed">
        <div class="flex items-center gap-3">
          <UiSpinner />
          <p class="min-w-0 flex-1 break-words text-[0.9375rem]">{{ copy.waiting }}</p>
        </div>
      </template>

      <UiNotice v-else tone="warn" class="break-words" :message="copy.waitingFailed" />

      <div class="flex flex-col gap-2.5 sm:flex-row sm:flex-wrap sm:items-center sm:gap-3">
        <UiButton variant="quiet" class="w-full whitespace-normal! text-center sm:w-auto" @click="checkNow">{{ copy.checkNow }}</UiButton>
        <UiButton
          v-if="waitingFailed"
          variant="ghost"
          class="w-full whitespace-normal! text-center sm:w-auto"
          @click="backToReady(); waitingFailed = false"
        >
          {{ copy.recordAgain }}
        </UiButton>
      </div>
    </div>

    <!-- 4. Done. -->
    <div v-else class="space-y-5 rounded-3xl border border-[var(--line)] bg-[var(--surface)] p-5 sm:p-6">
      <div class="space-y-1">
        <p class="label">{{ copy.doneTitle }}</p>
        <p class="tnum display text-[2.5rem] leading-none">{{ assessedLevel ?? user?.currentLevel ?? '—' }}</p>
        <p class="text-[0.8125rem] text-[var(--ink-faint)]">{{ copy.doneLevel }}</p>
      </div>

      <p class="break-words text-[0.9375rem] leading-[1.8] text-[var(--ink-muted)]">{{ copy.doneBody }}</p>

      <UiButtonLink to="/roadmap" variant="primary" size="lg" class="w-full whitespace-normal! text-center sm:w-auto">
        {{ copy.openRoadmap }}
      </UiButtonLink>
    </div>

    <!-- The clarity evidence for this assessment, when available. -->
    <PronunciationPanel v-if="stage === 'done' && displayedPronunciation" :feedback="displayedPronunciation" />
  </section>
</template>
