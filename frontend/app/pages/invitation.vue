<script setup lang="ts">
/** An invited person chooses their password. The token is in the fragment of the link: it is never sent in a URL. */
definePageMeta({ layout: 'bare', public: true })
const app = useAppConfig().rocket
useHead({ title: `Invitation · ${app.name}`, meta: [{ name: 'referrer', content: 'no-referrer' }] })

const auth = useAuth()
const config = useRuntimeConfig()
const MIN_LENGTH = 12

const token = ref('')
const invited = ref<{ email: string, name: string } | null>(null)
const state = ref<'loading' | 'ready' | 'invalid'>('loading')
const error = ref<string | null>(null)
const saving = ref(false)
const form = reactive({ password: '', confirmation: '' })

const missing = computed(() => MIN_LENGTH - form.password.length)
const mismatch = computed(() => form.confirmation.length > 0 && form.confirmation !== form.password)
const canSubmit = computed(() => missing.value <= 0 && form.password === form.confirmation && !saving.value)

function post<T>(path: string, body: Record<string, string>) {
  return $fetch<T>(`/api/invitations/${path}`, { baseURL: config.public.apiBase, method: 'POST', body })
}

onMounted(async () => {
  token.value = window.location.hash.slice(1)
  try {
    invited.value = await post<{ email: string, name: string }>('check', { token: token.value })
    state.value = 'ready'
  }
  catch {
    state.value = 'invalid'
  }
})

async function submit() {
  if (!canSubmit.value) return
  saving.value = true
  error.value = null
  try {
    const session = await post<{ token: string }>('accept', { token: token.value, password: form.password })
    await auth.startSession(session.token)
    await navigateTo('/', { replace: true })
  }
  catch (e) {
    error.value = apiErrorMessage(e)
  }
  finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="flex min-h-dvh items-center justify-center p-4">
    <UCard class="w-full max-w-md" data-testid="invitation">
      <template #header>
        <div class="flex items-center gap-2 text-lg font-semibold">
          <UIcon :name="app.icon" class="size-6 text-primary" />
          {{ app.name }}
        </div>
      </template>

      <div v-if="state === 'loading'" class="flex items-center gap-3 text-sm text-muted">
        <UIcon name="i-lucide-loader-circle" class="size-5 animate-spin" />
        Vérification de l’invitation…
      </div>

      <div v-else-if="state === 'invalid'" class="flex flex-col gap-4">
        <UAlert
          color="warning"
          variant="subtle"
          icon="i-lucide-link-2-off"
          title="Ce lien ne fonctionne plus"
          description="Il a expiré, ou il a déjà servi. Demandez un nouveau lien à la personne qui vous a invité."
        />
        <UButton to="/login" label="Se connecter" color="neutral" variant="outline" block />
      </div>

      <form v-else class="flex flex-col gap-4" @submit.prevent="submit">
        <div>
          <p class="text-lg font-semibold text-highlighted">
            Choisissez votre mot de passe
          </p>
          <p class="mt-1 text-sm text-muted">
            Il vous servira pour toutes vos applications, avec l’adresse {{ invited?.email }}.
          </p>
        </div>
        <input type="hidden" autocomplete="username" :value="invited?.email">
        <UFormField label="Mot de passe" required :hint="`${MIN_LENGTH} caractères minimum`" :error="form.password && missing > 0 ? `Encore ${missing} caractère(s)` : undefined">
          <UInput v-model="form.password" type="password" autocomplete="new-password" class="w-full" autofocus />
        </UFormField>
        <UFormField label="Confirmation" required :error="mismatch ? 'Les mots de passe ne correspondent pas' : undefined">
          <UInput v-model="form.confirmation" type="password" autocomplete="new-password" class="w-full" />
        </UFormField>
        <UAlert v-if="error" color="error" variant="subtle" :description="error" icon="i-lucide-circle-alert" />
        <UButton type="submit" label="Activer mon compte" block :loading="saving" :disabled="!canSubmit" />
      </form>
    </UCard>
  </div>
</template>
