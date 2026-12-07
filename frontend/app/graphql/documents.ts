/**
 * GraphQL documents, in one place so a page never carries a query string.
 *
 * Selection sets mirror the SDL: `me` and `roadmap` are owner-scoped on the
 * server, and `generateRoadmap` is idempotent, so the client re-reads the
 * roadmap instead of trusting the mutation's own payload.
 */

/**
 * The pronunciation evidence one assessment carries.
 *
 * Shared by the `assessmentReady` subscription and `me.latestAssessment`,
 * because the level screen reads the same block from whichever of the two
 * arrives: the push for the recording it just took, the query after a reload.
 */
export const PRONUNCIATION_FIELDS = /* GraphQL */ `
  pronunciation {
    band
    clarityPercent
    uncertainThreshold
    isThinSample
    advice
    uncertainWords {
      word
      confidence
    }
  }
`

export const ME_QUERY = /* GraphQL */ `
  query Me {
    me {
      id
      name
      email
      emailVerifiedAt
      targetLanguage
      currentLevel
      levelSource
      previousLevel
      lastCalibratedAt
      calibrationDismissedAt
      calibrationSessionsCount
      calibrationTargetCount
      voiceConsentAt
      latestAssessment {
        id
        status
        cefrLevel
        ${PRONUNCIATION_FIELDS}
      }
    }
  }
`

export const RECORD_VOICE_CONSENT_MUTATION = /* GraphQL */ `
  mutation RecordVoiceConsent {
    recordVoiceConsent {
      id
      voiceConsentAt
    }
  }
`

export const LOGIN_MUTATION = /* GraphQL */ `
  mutation Login($email: String!, $password: String!) {
    login(email: $email, password: $password) {
      id
      name
    }
  }
`

export const REGISTER_MUTATION = /* GraphQL */ `
  mutation Register($name: String!, $email: String!, $password: String!, $targetLanguage: String!) {
    register(name: $name, email: $email, password: $password, targetLanguage: $targetLanguage) {
      id
      name
    }
  }
`

export const LOGOUT_MUTATION = /* GraphQL */ `
  mutation Logout {
    logout
  }
`


export const UPDATE_PROFILE_MUTATION = /* GraphQL */ `
  mutation UpdateProfile($name: String!, $email: String!, $currentPassword: String) {
    updateProfile(name: $name, email: $email, currentPassword: $currentPassword) {
      id
      name
      email
      emailVerifiedAt
    }
  }
`


export const UPDATE_PASSWORD_MUTATION = /* GraphQL */ `
  mutation UpdatePassword($currentPassword: String!, $newPassword: String!) {
    updatePassword(currentPassword: $currentPassword, newPassword: $newPassword)
  }
`

export const FORGOT_PASSWORD_MUTATION = /* GraphQL */ `
  mutation ForgotPassword($email: String!) {
    forgotPassword(email: $email)
  }
`

export const RESET_PASSWORD_MUTATION = /* GraphQL */ `
  mutation ResetPassword($token: String!, $email: String!, $password: String!) {
    resetPassword(token: $token, email: $email, password: $password)
  }
`

export const SEND_EMAIL_VERIFICATION_MUTATION = /* GraphQL */ `
  mutation SendEmailVerificationNotification {
    sendEmailVerificationNotification
  }
`

export const VERIFY_EMAIL_MUTATION = /* GraphQL */ `
  mutation VerifyEmail($id: ID!, $hash: String!, $expires: Int!, $signature: String!) {
    verifyEmail(id: $id, hash: $hash, expires: $expires, signature: $signature)
  }
`

export const ROADMAP_QUERY = /* GraphQL */ `
  query Roadmap {
    roadmap {
      id
      title
      status
      lessonCards {
        id
        orderIndex
        status
        practicePrompt
        recentMistakeCount
        needsPractice
        cheatSheet {
          rule
          formula
          examples
          pitfalls
        }
        grammarPoint {
          id
          code
          title
          category
          level
          prerequisites {
            code
            title
          }
        }
      }
    }
  }
`

export const GENERATE_ROADMAP_MUTATION = /* GraphQL */ `
  mutation GenerateRoadmap {
    generateRoadmap {
      id
      title
    }
  }
`

export const CREATE_ASSESSMENT_UPLOAD_URL_MUTATION = /* GraphQL */ `
  mutation CreateAssessmentUploadUrl($contentType: String!) {
    createAssessmentUploadUrl(contentType: $contentType) {
      uploadUrl
      fileUrl
      fields {
        name
        value
      }
    }
  }
`

export const SUBMIT_ASSESSMENT_MUTATION = /* GraphQL */ `
  mutation SubmitAssessment($audioUrl: String!) {
    submitAssessment(audioUrl: $audioUrl) {
      id
      status
      cefrLevel
    }
  }
`

/**
 * Sent over HTTP rather than a socket: Lighthouse picks the Pusher channel from
 * `extensions.lighthouse_subscriptions.channel` and routes the event to the
 * socket named in the `X-Socket-ID` header, so the caller supplies both.
 */
export const ASSESSMENT_READY_SUBSCRIPTION = /* GraphQL */ `
  subscription AssessmentReady($userId: ID!) {
    assessmentReady(userId: $userId) {
      id
      status
      cefrLevel
      ${PRONUNCIATION_FIELDS}
    }
  }
`

/**
 * Scenario catalogue for the learner's target language.
 *
 * Deliberately narrower than the SDL: `aiGoal` and `complications` are the
 * agent's private side of the role-play, and sending them to the browser would
 * turn the scene into a script the learner reads instead of a conversation.
 */
export const SCENARIO_FIELDS = /* GraphQL */ `
  code
  title
  summary
  level
  register
  setting
  aiRole
  learnerRole
  learnerGoal
  usefulPhrases
  isCustom
  userPrompt
`

export const SCENARIOS_QUERY = /* GraphQL */ `
  query Scenarios {
    scenarios {
      ${SCENARIO_FIELDS}
    }
  }
`

export const DRAFT_CUSTOM_SCENARIO_MUTATION = /* GraphQL */ `
  mutation DraftCustomScenario($prompt: String!, $register: String, $level: CefrLevel, $code: String) {
    draftCustomScenario(prompt: $prompt, register: $register, level: $level, code: $code) {
      ${SCENARIO_FIELDS}
    }
  }
`

export const CONFIRM_CUSTOM_SCENARIO_MUTATION = /* GraphQL */ `
  mutation ConfirmCustomScenario($input: ConfirmCustomScenarioInput!) {
    confirmCustomScenario(input: $input) {
      ${SCENARIO_FIELDS}
    }
  }
`

export const DELETE_CUSTOM_SCENARIO_MUTATION = /* GraphQL */ `
  mutation DeleteCustomScenario($code: String!) {
    deleteCustomScenario(code: $code)
  }
`

/**
 * One mutation for all spoken modes (lesson, scenario, or placement interview).
 *
 * The backend enforces a strict 3-way XOR; sending exactly one variable
 * selects the mode.
 */
export const REQUEST_VOICE_TOKEN_MUTATION = /* GraphQL */ `
  mutation RequestVoiceToken($lessonCardId: ID, $scenarioCode: String, $assessment: Boolean) {
    requestVoiceToken(lessonCardId: $lessonCardId, scenarioCode: $scenarioCode, assessment: $assessment) {
      id
      kind
      status
      livekitUrl
      livekitToken
      failReason
      durationSec
      lessonCard {
        id
        practicePrompt
        cheatSheet {
          rule
          formula
          examples
          pitfalls
        }
        grammarPoint {
          id
          code
          title
          category
        }
      }
    }
  }
`

export const SELECT_INITIAL_LEVEL_MUTATION = /* GraphQL */ `
  mutation SelectInitialLevel($level: CefrLevel!, $source: LevelSource!) {
    selectInitialLevel(level: $level, source: $source) {
      id
      currentLevel
      levelSource
    }
  }
`

export const DISMISS_CALIBRATION_NOTICE_MUTATION = /* GraphQL */ `
  mutation DismissCalibrationNotice {
    dismissCalibrationNotice {
      id
      calibrationDismissedAt
    }
  }
`

export const FINISH_VOICE_SESSION_MUTATION = /* GraphQL */ `
  mutation FinishVoiceSession($id: ID!) {
    finishVoiceSession(id: $id) {
      id
      status
      durationSec
      analyzed
    }
  }
`

export const VOICE_SESSION_FEEDBACK_FIELDS = /* GraphQL */ `
  id
  status
  analyzed
  failReason
  durationSec
  lessonCard {
    id
    orderIndex
    status
    practicePrompt
    grammarPoint {
      id
      code
      title
      category
    }
  }
  scenario {
    ${SCENARIO_FIELDS}
  }
  goalReview {
    goalAchieved
    missedExpressions
  }
  mistakes {
    id
    userUtterance
    correction
    explanation
    grammarPoint {
      id
      code
      title
      category
    }
  }
`

export const VOICE_SESSION_QUERY = /* GraphQL */ `
  query VoiceSession($id: ID!) {
    voiceSession(id: $id) {
      ${VOICE_SESSION_FEEDBACK_FIELDS}
    }
  }
`

export const SESSION_FEEDBACK_READY_SUBSCRIPTION = /* GraphQL */ `
  subscription SessionFeedbackReady($sessionId: ID!) {
    sessionFeedbackReady(sessionId: $sessionId) {
      ${VOICE_SESSION_FEEDBACK_FIELDS}
    }
  }
`

export const REVIEW_ITEM_FIELDS = /* GraphQL */ `
  id
  grammarPoint {
    id
    code
    title
    category
  }
  easeFactor
  intervalDays
  repetitionNumber
  nextReviewAt
`

/**
 * The queue's view of an item: the SM-2 state plus the mistake it was born
 * from, which is the recall prompt. The submit mutation deliberately does not
 * request this — it would cost the resolver one extra lookup per grading.
 */
export const REVIEW_PROMPT_FIELDS = /* GraphQL */ `
  ${REVIEW_ITEM_FIELDS}
  latestMistake {
    userUtterance
    correction
    explanation
  }
`

export const DUE_REVIEWS_QUERY = /* GraphQL */ `
  query DueReviews {
    dueReviews {
      ${REVIEW_PROMPT_FIELDS}
    }
  }
`

export const SUBMIT_REVIEW_RESULT_MUTATION = /* GraphQL */ `
  mutation SubmitReviewResult($grammarPointId: ID!, $quality: Int!) {
    submitReviewResult(grammarPointId: $grammarPointId, quality: $quality) {
      ${REVIEW_ITEM_FIELDS}
    }
  }
`

export const COMPLETE_LESSON_CARD_MUTATION = /* GraphQL */ `
  mutation CompleteLessonCard($lessonCardId: ID!) {
    completeLessonCard(lessonCardId: $lessonCardId) {
      id
      orderIndex
      status
    }
  }
`

export const RECURRING_MISTAKES_QUERY = /* GraphQL */ `
  query RecurringMistakes {
    recurringMistakes {
      grammarPoint {
        id
        title
        category
      }
      sessionCount
      mistakeCount
      lastMistakeAt
    }
  }
`

export const DELETE_ACCOUNT_MUTATION = /* GraphQL */ `
  mutation DeleteAccount($password: String!, $confirmation: String!) {
    deleteAccount(password: $password, confirmation: $confirmation)
  }
`


/**
 * The public pricing table. Codes and numbers only; the Japanese copy is keyed
 * by `code` in `constants/strings.ts`.
 */
export const BILLING_PLANS_QUERY = /* GraphQL */ `
  query BillingPlans {
    billingPlans {
      code
      monthlyPriceJpy
      yearlyPriceJpy
      includedMinutes
    }
  }
`

/**
 * The learner's plan and the current monthly allowance. Both the free and the
 * paid allowance reset monthly, so `resetsAt` is always set.
 */
export const BILLING_OVERVIEW_QUERY = /* GraphQL */ `
  query BillingOverview {
    billingOverview {
      planCode
      status
      interval
      includedMinutes
      usedMinutes
      remainingMinutes
      resetsAt
      currentPeriodEnd
      cancelAtPeriodEnd
      canManage
      hasSubscription
    }
  }
`

export const CREATE_CHECKOUT_SESSION_MUTATION = /* GraphQL */ `
  mutation CreateCheckoutSession($planCode: String!, $interval: BillingInterval!) {
    createCheckoutSession(planCode: $planCode, interval: $interval) {
      url
    }
  }
`

export const CREATE_BILLING_PORTAL_SESSION_MUTATION = /* GraphQL */ `
  mutation CreateBillingPortalSession {
    createBillingPortalSession {
      url
    }
  }
`
