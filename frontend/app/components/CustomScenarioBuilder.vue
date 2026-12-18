<script setup lang="ts">
import { useMutation } from '@urql/vue'
import { computed, reactive, ref, watch } from 'vue'
import {
  CONFIRM_CUSTOM_SCENARIO_MUTATION,
  DRAFT_CUSTOM_SCENARIO_MUTATION,
} from '~/graphql/documents'
import type { CefrLevel, Scenario } from '~/types/graphql'
import { graphQLErrorMessageFor } from '~/utils/graphql-error'
import { talk } from '~/constants/strings'

const props = withDefaults(
  defineProps<{
    initialScenario?: Scenario | null
    defaultLevel?: CefrLevel
  }>(),
  {
    initialScenario: null,
    defaultLevel: 'B1',
  },
)

const emit = defineEmits<{
  saved: [scenario: Scenario, startImmediately: boolean]
  cancel: []
}>()

const levels: readonly CefrLevel[] = [
  'A1',
  'A2',
  'B1',
  'B2',
  'C1',
]

const registers = [
  { value: 'neutral', label: talk.register.neutral },
  { value: 'formal', label: talk.register.formal },
  { value: 'casual', label: talk.register.casual },
] as const

const step = ref<'prompt' | 'confirm'>(props.initialScenario ? 'confirm' : 'prompt')
const promptText = ref(props.initialScenario?.userPrompt ?? '')
const errorMessage = ref<string | null>(null)

const form = reactive({
  code: props.initialScenario?.code ?? '',
  title: props.initialScenario?.title ?? '',
  summary: props.initialScenario?.summary ?? '',
  level: (props.initialScenario?.level ?? props.defaultLevel) as CefrLevel,
  register: props.initialScenario?.register ?? 'neutral',
  setting: props.initialScenario?.setting ?? '',
  aiRole: props.initialScenario?.aiRole ?? '',
  learnerRole: props.initialScenario?.learnerRole ?? '',
  learnerGoal: props.initialScenario?.learnerGoal ?? '',
  usefulPhrases: props.initialScenario?.usefulPhrases?.length
    ? [...props.initialScenario.usefulPhrases]
    : ['', '', ''],
})

function applyDraft(scenario: Scenario): void {
  form.code = scenario.code
  form.title = scenario.title
  form.summary = scenario.summary
  form.level = scenario.level
  form.register = scenario.register
  form.setting = scenario.setting
  form.aiRole = scenario.aiRole
  form.learnerRole = scenario.learnerRole
  form.learnerGoal = scenario.learnerGoal
  form.usefulPhrases = scenario.usefulPhrases.length >= 3
    ? [...scenario.usefulPhrases]
    : [...scenario.usefulPhrases, '', '', ''].slice(0, 3)

  if (scenario.userPrompt) {
    promptText.value = scenario.userPrompt
  }
}

watch(
  () => props.initialScenario,
  (next) => {
    if (next) {
      applyDraft(next)
      step.value = 'confirm'
    }
  },
)

const draftMutation = useMutation(DRAFT_CUSTOM_SCENARIO_MUTATION)
const confirmMutation = useMutation(CONFIRM_CUSTOM_SCENARIO_MUTATION)

const drafting = ref(false)
const confirming = ref(false)

const canDraft = computed(() => promptText.value.trim().length >= 3 && !drafting.value && !confirming.value)

const canConfirm = computed(() => {
  if (confirming.value || drafting.value) {
    return false
  }

  const requiredFields = [
    form.code,
    form.title,
    form.summary,
    form.setting,
    form.aiRole,
    form.learnerRole,
    form.learnerGoal,
  ]

  if (requiredFields.some((val) => val.trim() === '')) {
    return false
  }

  const nonEmptyPhrases = form.usefulPhrases.filter((phrase) => phrase.trim() !== '')
  return nonEmptyPhrases.length >= 3 && nonEmptyPhrases.length <= 5
})

async function requestDraft(): Promise<void> {
  if (!canDraft.value) {
    return
  }

  drafting.value = true
  errorMessage.value = null

  try {
    const result = await draftMutation.executeMutation({
      prompt: promptText.value.trim(),
      register: form.register,
      level: form.level,
      code: form.code || null,
    })

    if (result.error) {
      errorMessage.value = graphQLErrorMessageFor(result.error, {
        fallback: talk.custom.draftError,
      })
      return
    }

    const drafted = result.data?.draftCustomScenario as Scenario | undefined
    if (!drafted) {
      errorMessage.value = talk.custom.draftError
      return
    }

    applyDraft(drafted)
    step.value = 'confirm'
  } finally {
    drafting.value = false
  }
}

function addPhrase(): void {
  if (form.usefulPhrases.length < 5) {
    form.usefulPhrases.push('')
  }
}

function removePhrase(index: number): void {
  if (form.usefulPhrases.length > 3) {
    form.usefulPhrases.splice(index, 1)
  }
}

async function submitConfirm(startImmediately: boolean): Promise<void> {
  if (!canConfirm.value) {
    return
  }

  confirming.value = true
  errorMessage.value = null

  try {
    const cleanPhrases = form.usefulPhrases
      .map((phrase) => phrase.trim())
      .filter((phrase) => phrase !== '')
      .slice(0, 5)

    const result = await confirmMutation.executeMutation({
      input: {
        code: form.code,
        title: form.title.trim(),
        summary: form.summary.trim(),
        level: form.level,
        register: form.register,
        setting: form.setting.trim(),
        aiRole: form.aiRole.trim(),
        learnerRole: form.learnerRole.trim(),
        learnerGoal: form.learnerGoal.trim(),
        usefulPhrases: cleanPhrases,
      },
    })

    if (result.error) {
      errorMessage.value = graphQLErrorMessageFor(result.error, {
        fallback: talk.custom.confirmError,
      })
      return
    }

    const confirmed = result.data?.confirmCustomScenario as Scenario | undefined
    if (!confirmed) {
      errorMessage.value = talk.custom.confirmError
      return
    }

    emit('saved', confirmed, startImmediately)
  } finally {
    confirming.value = false
  }
}
</script>

<template>
  <div
    data-testid="custom-scenario-builder"
    class="min-w-0 space-y-5 rounded-3xl border border-[var(--line-strong)] bg-[var(--surface)] p-4 sm:space-y-6 sm:p-7"
  >
    <UiNotice v-if="errorMessage" :message="errorMessage" />

    <!-- Step 1: Short prompt input for AI refinement -->
    <form
      v-if="step === 'prompt'"
      class="space-y-5"
      @submit.prevent="requestDraft"
    >
      <div class="space-y-1.5">
        <p class="label">{{ talk.custom.stepPromptLabel }}</p>
        <h2 class="display break-words text-[1.25rem] leading-snug tracking-[0.01em] sm:text-[1.375rem]">
          {{ talk.custom.stepPromptTitle }}
        </h2>
        <p class="break-words text-[0.875rem] leading-relaxed text-[var(--ink-muted)]">
          {{ talk.custom.stepPromptHint }}
        </p>
      </div>

      <div class="space-y-2">
        <label for="custom-scenario-prompt" class="label block">
          {{ talk.custom.promptLabel }}
        </label>
        <textarea
          id="custom-scenario-prompt"
          v-model="promptText"
          data-testid="custom-scenario-prompt-input"
          rows="3"
          maxlength="500"
          :placeholder="talk.custom.promptPlaceholder"
          class="min-h-[5.5rem] w-full min-w-0 rounded-2xl border border-[var(--line)] bg-[var(--surface-sunken)] px-4 py-3 text-base leading-relaxed text-[var(--ink)] placeholder:text-[var(--ink-faint)] focus:border-[var(--accent)] focus:outline-none"
        />
      </div>

      <div class="grid gap-4 sm:grid-cols-2">
        <div class="min-w-0 space-y-2">
          <label for="custom-scenario-register" class="label block">
            {{ talk.custom.toneLabel }}
          </label>
          <select
            id="custom-scenario-register"
            v-model="form.register"
            data-testid="custom-scenario-register-select"
            class="min-h-12 w-full min-w-0 rounded-xl border border-[var(--line)] bg-[var(--surface-sunken)] px-3.5 py-2.5 text-base text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
          >
            <option v-for="reg in registers" :key="reg.value" :value="reg.value">
              {{ reg.label }}
            </option>
          </select>
        </div>

        <div class="min-w-0 space-y-2">
          <label for="custom-scenario-level" class="label block">
            {{ talk.custom.levelLabel }}
          </label>
          <select
            id="custom-scenario-level"
            v-model="form.level"
            data-testid="custom-scenario-level-select"
            class="min-h-12 w-full min-w-0 rounded-xl border border-[var(--line)] bg-[var(--surface-sunken)] px-3.5 py-2.5 text-base text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
          >
            <option v-for="lvl in levels" :key="lvl" :value="lvl">
              {{ lvl }}
            </option>
          </select>
        </div>
      </div>

      <div class="flex flex-col gap-2.5 pt-1 sm:flex-row sm:flex-wrap sm:items-center sm:gap-3">
        <UiButton
          type="submit"
          variant="primary"
          size="lg"
          :loading="drafting"
          :disabled="!canDraft"
          class="w-full sm:w-auto"
          data-testid="custom-scenario-draft-submit"
        >
          {{ drafting ? talk.custom.drafting : talk.custom.draftCta }}
        </UiButton>

        <UiButton
          type="button"
          variant="ghost"
          size="lg"
          :disabled="drafting"
          class="w-full sm:w-auto"
          @click="emit('cancel')"
        >
          {{ talk.custom.cancel }}
        </UiButton>
      </div>
    </form>

    <!-- Step 2: Review AI-refined prompt & confirm -->
    <div v-else class="space-y-6" data-testid="custom-scenario-confirm-step">
      <div class="space-y-2">
        <p class="label text-[var(--accent)]">{{ talk.custom.stepConfirmLabel }}</p>
        <h2 class="display break-words text-[1.25rem] leading-snug tracking-[0.01em] sm:text-[1.375rem]">
          {{ talk.custom.stepConfirmTitle }}
        </h2>
        <p class="break-words text-[0.875rem] leading-relaxed text-[var(--ink-muted)]">
          {{ talk.custom.stepConfirmLead }}
        </p>
      </div>

      <!-- Prompt bar with one-click AI regeneration -->
      <div class="space-y-3 rounded-2xl border border-[var(--line)] bg-[var(--surface-sunken)] p-4">
        <label for="custom-scenario-regenerate-prompt" class="label block">
          {{ talk.custom.promptLabel }}
        </label>
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
          <input
            id="custom-scenario-regenerate-prompt"
            v-model="promptText"
            type="text"
            maxlength="500"
            class="min-h-12 w-full min-w-0 flex-1 rounded-xl border border-[var(--line)] bg-[var(--surface)] px-3.5 py-2.5 text-base text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none sm:min-h-11"
          >
          <UiButton
            type="button"
            variant="quiet"
            size="sm"
            class="min-h-11 w-full shrink-0 sm:min-h-9 sm:w-auto"
            :loading="drafting"
            :disabled="!canDraft"
            data-testid="custom-scenario-regenerate-button"
            @click="requestDraft"
          >
            {{ drafting ? talk.custom.regenerating : talk.custom.regenerateCta }}
          </UiButton>
        </div>
      </div>

      <!-- Editable visible fields of the AI-refined scenario -->
      <div class="grid gap-4 sm:grid-cols-2">
        <div class="min-w-0 space-y-1.5 sm:col-span-2">
          <label for="confirm-title" class="label block">{{ talk.custom.fieldTitle }}</label>
          <input
            id="confirm-title"
            v-model="form.title"
            data-testid="confirm-title-input"
            type="text"
            maxlength="140"
            class="min-h-12 w-full min-w-0 rounded-xl border border-[var(--line)] bg-[var(--surface-sunken)] px-3.5 py-2.5 text-base text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
          >
        </div>

        <div class="min-w-0 space-y-1.5 sm:col-span-2">
          <label for="confirm-summary" class="label block">{{ talk.custom.fieldSummary }}</label>
          <textarea
            id="confirm-summary"
            v-model="form.summary"
            data-testid="confirm-summary-input"
            rows="2"
            maxlength="260"
            class="w-full min-w-0 rounded-xl border border-[var(--line)] bg-[var(--surface-sunken)] px-3.5 py-2.5 text-base leading-relaxed text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
          />
        </div>

        <div class="min-w-0 space-y-1.5">
          <label for="confirm-register" class="label block">{{ talk.custom.toneLabel }}</label>
          <select
            id="confirm-register"
            v-model="form.register"
            class="min-h-12 w-full min-w-0 rounded-xl border border-[var(--line)] bg-[var(--surface-sunken)] px-3.5 py-2.5 text-base text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
          >
            <option v-for="reg in registers" :key="reg.value" :value="reg.value">
              {{ reg.label }}
            </option>
          </select>
        </div>

        <div class="min-w-0 space-y-1.5">
          <label for="confirm-level" class="label block">{{ talk.custom.levelLabel }}</label>
          <select
            id="confirm-level"
            v-model="form.level"
            class="min-h-12 w-full min-w-0 rounded-xl border border-[var(--line)] bg-[var(--surface-sunken)] px-3.5 py-2.5 text-base text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
          >
            <option v-for="lvl in levels" :key="lvl" :value="lvl">
              {{ lvl }}
            </option>
          </select>
        </div>

        <div class="min-w-0 space-y-1.5 sm:col-span-2">
          <label for="confirm-setting" class="label block">{{ talk.custom.fieldSetting }}</label>
          <textarea
            id="confirm-setting"
            v-model="form.setting"
            data-testid="confirm-setting-input"
            rows="2"
            maxlength="260"
            class="w-full min-w-0 rounded-xl border border-[var(--line)] bg-[var(--surface-sunken)] px-3.5 py-2.5 text-base leading-relaxed text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
          />
        </div>

        <div class="min-w-0 space-y-1.5">
          <label for="confirm-ai-role" class="label block">{{ talk.custom.fieldAiRole }}</label>
          <textarea
            id="confirm-ai-role"
            v-model="form.aiRole"
            data-testid="confirm-ai-role-input"
            rows="2"
            maxlength="200"
            class="w-full min-w-0 rounded-xl border border-[var(--line)] bg-[var(--surface-sunken)] px-3.5 py-2.5 text-base leading-relaxed text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
          />
        </div>

        <div class="min-w-0 space-y-1.5">
          <label for="confirm-learner-role" class="label block">{{ talk.custom.fieldLearnerRole }}</label>
          <textarea
            id="confirm-learner-role"
            v-model="form.learnerRole"
            data-testid="confirm-learner-role-input"
            rows="2"
            maxlength="200"
            class="w-full min-w-0 rounded-xl border border-[var(--line)] bg-[var(--surface-sunken)] px-3.5 py-2.5 text-base leading-relaxed text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
          />
        </div>

        <div class="min-w-0 space-y-1.5 sm:col-span-2">
          <label for="confirm-learner-goal" class="label block">{{ talk.custom.fieldLearnerGoal }}</label>
          <textarea
            id="confirm-learner-goal"
            v-model="form.learnerGoal"
            data-testid="confirm-learner-goal-input"
            rows="2"
            maxlength="220"
            class="w-full min-w-0 rounded-xl border border-[var(--line)] bg-[var(--surface-sunken)] px-3.5 py-2.5 text-base leading-relaxed text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none"
          />
        </div>

        <div class="min-w-0 space-y-2.5 sm:col-span-2">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="label">{{ talk.custom.fieldPhrases }}</span>
            <button
              v-if="form.usefulPhrases.length < 5"
              type="button"
              class="inline-flex min-h-11 items-center rounded-lg px-2.5 -mr-2 text-[0.8125rem] font-medium text-[var(--accent)] hover:underline sm:min-h-9"
              @click="addPhrase"
            >
              + {{ talk.custom.addPhrase }}
            </button>
          </div>

          <div class="space-y-2">
            <div
              v-for="(_, index) in form.usefulPhrases"
              :key="index"
              class="flex items-center gap-2"
            >
              <input
                v-model="form.usefulPhrases[index]"
                :data-testid="`confirm-phrase-input-${index}`"
                type="text"
                maxlength="160"
                class="min-h-12 min-w-0 flex-1 rounded-xl border border-[var(--line)] bg-[var(--surface-sunken)] px-3.5 py-2.5 text-base text-[var(--ink)] focus:border-[var(--accent)] focus:outline-none sm:min-h-11"
              >
              <button
                v-if="form.usefulPhrases.length > 3"
                type="button"
                class="inline-flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-xl border border-[var(--line)] px-3 text-[0.8125rem] text-[var(--ink-muted)] transition-colors hover:border-[var(--line-strong)] hover:text-[var(--ink)] sm:min-h-9 sm:border-0 sm:px-2"
                @click="removePhrase(index)"
              >
                {{ talk.custom.removePhrase }}
              </button>
            </div>
          </div>
        </div>
      </div>

      <div class="flex flex-col gap-2.5 border-t border-[var(--line)] pt-4 sm:flex-row sm:flex-wrap sm:items-center sm:gap-3">
        <UiButton
          type="button"
          variant="primary"
          size="lg"
          :loading="confirming"
          :disabled="!canConfirm"
          class="w-full sm:w-auto"
          data-testid="custom-scenario-confirm-start"
          @click="submitConfirm(true)"
        >
          {{ confirming ? talk.custom.confirming : talk.custom.confirmAndStart }}
        </UiButton>

        <div class="flex flex-wrap items-center gap-2 sm:contents">
          <UiButton
            type="button"
            variant="quiet"
            size="lg"
            :loading="confirming"
            :disabled="!canConfirm"
            class="min-w-[10rem] flex-1 sm:flex-initial"
            data-testid="custom-scenario-confirm-save"
            @click="submitConfirm(false)"
          >
            {{ talk.custom.confirmAndSave }}
          </UiButton>

          <UiButton
            type="button"
            variant="ghost"
            size="lg"
            :disabled="confirming || drafting"
            class="min-w-[5.5rem]"
            @click="emit('cancel')"
          >
            {{ talk.custom.cancel }}
          </UiButton>
        </div>
      </div>
    </div>
  </div>
</template>
