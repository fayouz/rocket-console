<script setup lang="ts">
import type { AccessGrid, AccessPerson, Invitation } from '~/types/console'

definePageMeta({ admin: true })
// Who uses which application of the suite: people × applications, kept in Rocket Auth.
const api = useApi()
const toast = useToast()
useHead({ title: `Accès · ${useAppConfig().rocket.name}` })

// The message is kept here: useAsyncData would lose the answer of the API.
const error = ref<string | null>(null)
const { data: grid, status, refresh } = await useAsyncData('access', async () => {
  error.value = null
  return await api<AccessGrid>('/api/access').catch((e: unknown) => {
    error.value = apiErrorMessage(e)
    return null
  })
})
const fail = (title: string) => (e: unknown) => {
  toast.add({ title, description: apiErrorMessage(e), color: 'error' })
}

const busy = ref<string | null>(null)
async function change(key: string, url: string, method: 'PUT' | 'PATCH', body: Record<string, boolean>) {
  busy.value = key
  await api<AccessGrid>(url, { method, body }).then((updated) => { grid.value = updated }).catch(fail('Accès non modifié'))
  busy.value = null
}
const restrict = (app: string, restricted: boolean) => change(app, `/api/access/apps/${app}`, 'PATCH', { restricted })
const grant = (person: AccessPerson, app: string, allowed: boolean) => change(`${person.id}/${app}`, `/api/access/people/${person.id}/apps/${app}`, 'PUT', { allowed })

function why(person: AccessPerson, app: AccessGrid['apps'][number]): string | undefined {
  if (!app.restricted) return 'Ouverte à tout le monde'
  const group = person.access[app.id]?.group
  if (group) return `Par le groupe « ${group} », à changer dans Rocket Auth`
  if (!person.editable) return 'Groupes gérés dans l’annuaire'
  return undefined
}

// Invitation: the link is shown once, to pass on.
const inviting = ref(false)
const sending = ref(false)
const link = ref<Invitation | null>(null)
const form = reactive({ firstName: '', lastName: '', email: '', apps: [] as string[] })
const choices = computed(() => (grid.value?.apps ?? []).map(app => ({ value: app.id, label: app.name })))
// Not ticked, but open to everyone: this person would enter them too.
const leftOpen = computed(() => (grid.value?.apps ?? []).filter(app => !app.restricted && !form.apps.includes(app.id)))
const restricting = ref(false)
async function restrictLeftOpen() {
  restricting.value = true
  for (const app of leftOpen.value) await restrict(app.id, true)
  restricting.value = false
}
const directory = computed(() => grid.value?.people.some(person => !person.editable) ?? false)
function openInvite() {
  Object.assign(form, { firstName: '', lastName: '', email: '', apps: [] })
  inviting.value = true
}
async function invite() {
  sending.value = true
  try {
    link.value = await api<Invitation>('/api/access/invitations', { method: 'POST', body: form })
    inviting.value = false
    await refresh()
  }
  catch (e) {
    fail('Invitation non créée')(e)
  }
  finally {
    sending.value = false
  }
}
async function renew(person: AccessPerson) {
  await api<Invitation>(`/api/access/people/${person.id}/invitation`, { method: 'POST' }).then((invitation) => { link.value = invitation }).catch(fail('Lien non créé'))
}
async function copy() {
  await navigator.clipboard.writeText(link.value!.url)
  toast.add({ title: 'Lien copié', color: 'success' })
}
</script>

<template>
  <UDashboardPanel id="access">
    <template #header>
      <UDashboardNavbar title="Accès">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
        <template #right>
          <UButton v-if="grid && !grid.unavailable" icon="i-lucide-user-plus" label="Inviter" @click="openInvite" />
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <UAlert v-if="error" color="error" variant="subtle" icon="i-lucide-circle-alert" title="Accès indisponibles" :description="error" :actions="[{ label: 'Réessayer', color: 'neutral', variant: 'outline', onClick: () => { refresh() } }]" />
      <UAlert v-else-if="grid?.unavailable" color="warning" variant="subtle" icon="i-lucide-unplug" title="Accès indisponibles" :description="grid.unavailable" />

      <template v-else-if="grid">
        <div class="overflow-x-auto rounded-lg border border-default">
          <table class="w-full text-sm" data-testid="access-grid">
            <thead class="bg-elevated/50">
              <tr>
                <th class="sticky left-0 z-10 min-w-52 bg-default p-3 text-left align-bottom font-medium">
                  Personne
                </th>
                <th v-for="app in grid.apps" :key="app.id" class="min-w-36 p-3 align-bottom font-medium">
                  <div class="flex flex-col items-center gap-2">
                    <span class="flex items-center gap-1.5"><UIcon :name="app.icon ?? 'i-lucide-app-window'" class="size-4 text-primary" />{{ app.name }}</span>
                    <USwitch
                      size="sm"
                      :model-value="app.restricted"
                      :label="app.restricted ? 'Réservée' : 'Tout le monde'"
                      :aria-label="`Réserver ${app.name} à certaines personnes`"
                      :loading="busy === app.id"
                      :disabled="busy !== null"
                      @update:model-value="(value: boolean) => restrict(app.id, value)"
                    />
                  </div>
                </th>
              </tr>
            </thead>
            <tbody class="divide-y divide-default">
              <tr v-for="person in grid.people" :key="person.id" :class="{ 'opacity-50': !person.enabled }">
                <td class="sticky left-0 z-10 bg-default p-3">
                  <div class="flex flex-wrap items-center gap-2">
                    <span class="font-medium">{{ person.name }}</span>
                    <UBadge v-if="person.self" label="Moi" size="sm" color="neutral" variant="subtle" />
                    <UBadge v-if="person.admin" label="Admin Rocket Auth" size="sm" variant="subtle" />
                    <UBadge v-if="!person.enabled" label="Désactivé" size="sm" color="neutral" variant="subtle" />
                  </div>
                  <p v-if="person.name !== person.email" class="text-xs text-muted">
                    {{ person.email }}
                  </p>
                  <UButton v-if="person.invited" label="Invitation en attente : nouveau lien" icon="i-lucide-link" size="xs" variant="link" class="px-0" @click="renew(person)" />
                </td>
                <td v-for="app in grid.apps" :key="app.id" class="p-3 text-center">
                  <UTooltip :text="why(person, app)" :disabled="!why(person, app)">
                    <span class="inline-flex">
                      <UCheckbox
                        :model-value="person.access[app.id]?.allowed"
                        :disabled="busy !== null || !!why(person, app)"
                        :aria-label="`${person.name} : ${app.name}`"
                        @update:model-value="value => grant(person, app.id, value === true)"
                      />
                    </span>
                  </UTooltip>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <p class="text-sm text-muted">
          Réserver une application ne retire l’accès à personne : décocher ensuite les personnes concernées. Elles sont alors déconnectées de l’application.
        </p>
      </template>
      <USkeleton v-else-if="status === 'pending'" class="h-40 w-full" />

      <UModal v-model:open="inviting" title="Inviter une personne" description="Un seul compte pour toutes ses applications.">
        <template #body>
          <form id="invite" class="flex flex-col gap-4" @submit.prevent="invite">
            <div class="grid gap-3 sm:grid-cols-2">
              <UFormField label="Prénom">
                <UInput v-model="form.firstName" class="w-full" />
              </UFormField>
              <UFormField label="Nom">
                <UInput v-model="form.lastName" class="w-full" />
              </UFormField>
            </div>
            <UFormField label="Email" required>
              <UInput v-model="form.email" type="email" required class="w-full" />
            </UFormField>
            <UCheckboxGroup v-model="form.apps" legend="Applications auxquelles cette personne a accès" :items="choices" />
            <UAlert
              v-if="form.apps.length && leftOpen.length"
              color="warning"
              variant="subtle"
              icon="i-lucide-triangle-alert"
              :title="`Aussi accessibles, car ouvertes à tout le monde : ${leftOpen.map(app => app.name).join(', ')}`"
              :description="`Les réserver pour que cette personne n’y entre pas. Les personnes déjà inscrites gardent leur accès${directory ? ', sauf les comptes de l’annuaire' : ''}.`"
              :actions="[{ label: 'Réserver ces applications', color: 'warning', variant: 'solid', loading: restricting, onClick: () => { restrictLeftOpen() } }]"
            />
          </form>
        </template>
        <template #footer>
          <div class="flex w-full justify-end gap-2">
            <UButton label="Annuler" color="neutral" variant="ghost" @click="inviting = false" />
            <UButton type="submit" form="invite" label="Créer l’invitation" :loading="sending" :disabled="!form.apps.length" />
          </div>
        </template>
      </UModal>

      <UModal :open="link !== null" title="Lien d’invitation" :description="link ? `À transmettre à la personne : rien n’est envoyé automatiquement. Valable jusqu’au ${new Date(link.expiresAt).toLocaleDateString('fr-FR')}, une seule fois.` : ''" @update:open="(value: boolean) => { if (!value) link = null }">
        <template #body>
          <div class="flex items-center gap-2">
            <UInput :model-value="link?.url" readonly class="w-full font-mono" aria-label="Lien d’invitation" data-testid="invitation-link" />
            <UButton icon="i-lucide-copy" label="Copier" @click="copy" />
          </div>
        </template>
      </UModal>
    </template>
  </UDashboardPanel>
</template>
