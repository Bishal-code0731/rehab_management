<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div><h1 class="page-title">Staff</h1><p class="page-sub">Each person signs in with their own email and only sees what their role allows.</p></div>
      <Button v-if="auth.can('staff.manage')" label="Add staff" icon="pi pi-user-plus" @click="openForm()" />
    </div>
    <div class="card">
      <div class="p-4 flex flex-wrap gap-3 border-b border-slate-100">
        <IconField class="flex-1 min-w-[220px]"><InputIcon class="pi pi-search" /><InputText v-model="q" placeholder="Search name, email or staff ID" aria-label="Search staff" @input="debounced" /></IconField>
        <SelectButton v-model="status" :options="[{ l: 'Active', v: '' }, { l: 'Inactive', v: 'inactive' }, { l: 'All', v: 'all' }]" optionLabel="l" optionValue="v" :allowEmpty="false" @change="load(1)" />
      </div>
      <DataTable :value="rows" :loading="loading" lazy paginator :first="((meta.current_page || 1) - 1) * (meta.per_page || 15)" :rows="meta.per_page || 15" :totalRecords="meta.total || 0" @page="(e) => load(e.page + 1)" rowHover>
        <template #empty><EmptyState icon="pi-id-card" title="No staff found" :text="q ? 'Try a different search.' : ''" /></template>
        <Column header="Staff member"><template #body="{ data }">
          <button type="button" class="flex items-center gap-3 text-left group" :aria-label="`Open profile of ${data.name}`" @click="openProfile(data)">
            <img v-if="data.photo_url" :src="data.photo_url" :alt="`Photo of ${data.name}`" class="w-10 h-10 rounded-full object-cover border border-slate-200" loading="lazy" />
            <div v-else class="w-10 h-10 rounded-full bg-slate-100 text-slate-700 grid place-items-center text-xs font-semibold">{{ initials(data.name) }}</div>
            <div><div class="font-medium text-slate-800 group-hover:text-teal-700">{{ data.name }}</div>
              <div class="text-xs text-slate-500"><span class="font-mono">{{ data.staff_code }}</span> · {{ data.email }}</div></div>
          </button>
        </template></Column>
        <Column header="Contact"><template #body="{ data }"><span class="text-sm text-slate-600">{{ data.phone || '—' }}</span></template></Column>
        <Column header="Designation"><template #body="{ data }">{{ data.designation || '—' }}</template></Column>
        <Column header="Role"><template #body="{ data }"><Tag v-for="r in data.roles" :key="r" :value="r" :severity="r === 'Rehab Admin' ? 'contrast' : 'info'" class="mr-1" /></template></Column>
        <Column header="Security"><template #body="{ data }"><div class="flex gap-1">
          <Tag v-if="data.two_factor_enabled" value="2FA" severity="success" /><Tag v-if="data.locked" value="Locked" severity="danger" /><Tag v-if="!data.is_active" value="Inactive" severity="secondary" /></div></template></Column>
        <Column header="Last sign-in" headerClass="whitespace-nowrap"><template #body="{ data }"><span class="text-sm text-slate-600 whitespace-nowrap">{{ data.last_login_at ? dateTime(data.last_login_at) : 'Never' }}</span></template></Column>
        <Column style="width: 150px"><template #body="{ data }">
          <Button icon="pi pi-eye" text rounded v-tooltip.top="'View profile'" :aria-label="`View profile of ${data.name}`" @click="openProfile(data)" />
          <template v-if="auth.can('staff.manage')">
            <Button icon="pi pi-pencil" text rounded v-tooltip.top="'Edit'" :aria-label="`Edit ${data.name}`" @click="openForm(data)" />
            <Button icon="pi pi-key" text rounded v-tooltip.top="'Set temporary password'" :aria-label="`Set temporary password for ${data.name}`" @click="openReset(data)" />
          </template></template></Column>
      </DataTable>
    </div>

    <!-- Create / edit -->
    <Dialog v-model:visible="show" modal :header="editing ? `Edit staff profile: ${editing.name}` : 'Register new staff'" :style="{ width: '860px' }" :breakpoints="{ '900px': '96vw' }">
      <form class="space-y-6" @submit.prevent="save">
        <section class="grid md:grid-cols-[auto_1fr] gap-6">
          <div>
            <label class="field-label">Passport-size photo</label>
            <PhotoInput v-model="photoFile" :currentUrl="editing?.photo_url" @remove="photoRemoved = true" />
            <p v-if="errors.photo" class="field-error">{{ errors.photo[0] }}</p>
          </div>
          <div class="grid sm:grid-cols-2 gap-4">
            <Field label="Staff ID" :hint="editing ? '' : 'Assigned automatically when the account is created.'">
              <InputText :modelValue="editing ? editing.staff_code : 'Auto-generated'" disabled aria-label="Staff ID" />
            </Field>
            <Field label="Full name *" :error="errors.name"><InputText v-model="form.name" aria-label="Full name" /></Field>
            <Field label="Contact number *" :error="errors.phone"><InputText v-model="form.phone" aria-label="Contact number" inputmode="tel" /></Field>
            <Field label="Email (login) *" :error="errors.email" hint="Used to sign in and for notifications."><InputText v-model="form.email" type="email" aria-label="Email" /></Field>
            <Field label="Joining date *" :error="errors.joining_date"><InputText v-model="form.joining_date" type="date" :max="today()" aria-label="Joining date" /></Field>
            <Field label="Designation *" :error="errors.designation"><InputText v-model="form.designation" placeholder="Counselor, Accountant…" aria-label="Designation" /></Field>
          </div>
        </section>

        <section>
          <div class="section-title mb-3"><i class="pi pi-map-marker text-teal-600" /> Address</div>
          <AddressPicker :model="form" prefix="" :error="errors.address || errors.local_level_code || errors.ward_number || errors.province || errors.district" />
        </section>

        <section class="grid sm:grid-cols-2 gap-4">
          <div class="sm:col-span-2 section-title"><i class="pi pi-shield text-teal-600" /> Access</div>
          <Field label="Role *" :error="errors.role" hint="Controls which sections they can open.">
            <Select v-model="form.role" :options="roles" optionLabel="name" optionValue="name" placeholder="Choose a role" aria-label="Role" :loading="!rolesLoaded" />
          </Field>
          <div v-if="editing" class="flex items-end pb-2">
            <label class="flex items-center gap-2 text-sm"><ToggleSwitch v-model="form.is_active" inputId="staff-active" /> Account active (inactive accounts cannot sign in)</label>
          </div>
          <p v-if="errors.is_active" class="field-error sm:col-span-2">{{ errors.is_active[0] }}</p>
          <template v-if="!editing">
            <Field label="Temporary password *" :error="errors.password" hint="They must change it at first sign-in."><Password v-model="form.password" toggleMask inputId="staff-pw" /></Field>
            <Field label="Confirm password *"><Password v-model="form.password_confirmation" :feedback="false" toggleMask inputId="staff-pw2" /></Field>
          </template>
        </section>

        <section>
          <div class="section-title mb-3"><i class="pi pi-folder text-teal-600" /> Identity documents &amp; certificates</div>
          <FileManager v-if="editing" :files="docs" :categories="docCategories" :uploadUrl="`/staff/${editing.id}/documents`" galleryKey="none" canUpload canDelete @changed="loadDocs(editing.id)" />
          <div v-else class="grid sm:grid-cols-2 gap-4">
            <Field v-for="(lbl, cat) in docCategories" :key="cat" :label="cat === 'identity' ? 'Identity documents' : 'Certificates'" hint="PDF, JPG, PNG, WEBP or Word, up to 10 MB each (max 10).">
              <div class="flex items-center gap-2 min-h-[42px]">
                <Button type="button" label="Choose files" icon="pi pi-paperclip" severity="secondary" outlined size="small" @click="pickers[cat].click()" />
                <span class="text-sm text-slate-600 truncate">{{ newDocs[cat].length ? newDocs[cat].map((f) => f.name).join(', ') : 'No files chosen' }}</span>
                <Button v-if="newDocs[cat].length" type="button" icon="pi pi-times" text rounded size="small" severity="secondary" aria-label="Clear chosen files" @click="newDocs[cat] = []" />
              </div>
              <input :ref="(el) => (pickers[cat] = el)" type="file" multiple class="hidden" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx" @change="(e) => pickDocs(cat, e)" />
            </Field>
          </div>
        </section>

        <div class="flex justify-end gap-2 pt-2 border-t border-slate-100"><Button label="Cancel" text severity="secondary" @click="show = false" /><Button type="submit" :label="editing ? 'Save changes' : 'Create account'" icon="pi pi-check" :loading="busy" /></div>
      </form>
    </Dialog>

    <!-- Profile -->
    <Dialog v-model:visible="showProfile" modal header="Staff profile" :style="{ width: '820px' }" :breakpoints="{ '860px': '96vw' }">
      <div v-if="profileLoading && !profile" class="py-12 text-center text-slate-400"><i class="pi pi-spin pi-spinner text-2xl" /></div>
      <div v-else-if="profile" class="space-y-6">
        <div class="flex flex-wrap gap-5 items-start">
          <div class="w-28 h-32 rounded-xl border border-slate-200 bg-slate-50 overflow-hidden grid place-items-center shrink-0">
            <img v-if="profile.photo_url" :src="profile.photo_url" :alt="`Photo of ${profile.name}`" class="w-full h-full object-cover" />
            <i v-else class="pi pi-user text-4xl text-slate-300" />
          </div>
          <div class="flex-1 min-w-[220px]">
            <div class="text-xl font-semibold text-slate-900">{{ profile.name }}</div>
            <div class="text-sm text-slate-500 mt-0.5">{{ profile.designation || '—' }}</div>
            <div class="flex flex-wrap gap-1.5 mt-3">
              <span class="chip bg-slate-100 text-slate-700 font-mono">{{ profile.staff_code }}</span>
              <Tag v-for="r in profile.roles" :key="r" :value="r" :severity="r === 'Rehab Admin' ? 'contrast' : 'info'" />
              <Tag :value="profile.is_active ? 'Active' : 'Inactive'" :severity="profile.is_active ? 'success' : 'secondary'" />
            </div>
          </div>
          <div v-if="auth.can('staff.manage')" class="flex gap-2">
            <Button label="Edit" icon="pi pi-pencil" size="small" outlined @click="editFromProfile" />
            <Button label="Temporary password" icon="pi pi-key" size="small" severity="secondary" outlined @click="resetFromProfile" />
          </div>
        </div>

        <dl class="grid sm:grid-cols-2 gap-x-6 gap-y-4 rounded-xl border border-slate-200 p-4">
          <div v-for="item in profileFacts" :key="item.label">
            <dt class="text-xs font-medium uppercase tracking-wide text-slate-500">{{ item.label }}</dt>
            <dd class="text-sm text-slate-800 mt-0.5 break-words">{{ item.value || '—' }}</dd>
          </div>
          <div>
            <dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Security</dt>
            <dd class="flex flex-wrap gap-1.5 mt-1">
              <Tag :value="profile.two_factor_enabled ? '2FA on' : '2FA off'" :severity="profile.two_factor_enabled ? 'success' : 'warn'" />
              <Tag :value="profile.locked ? 'Locked' : 'Not locked'" :severity="profile.locked ? 'danger' : 'secondary'" />
            </dd>
          </div>
        </dl>

        <div>
          <div class="section-title mb-3"><i class="pi pi-folder text-teal-600" /> Identity documents &amp; certificates</div>
          <div v-if="docsLoading" class="text-sm text-slate-400 py-4"><i class="pi pi-spin pi-spinner mr-2" />Loading files…</div>
          <FileManager v-else :files="docs" :categories="docCategories" :uploadUrl="`/staff/${profile.id}/documents`" galleryKey="none" :canUpload="auth.can('staff.manage')" :canDelete="auth.can('staff.manage')" @changed="loadDocs(profile.id)" />
        </div>
      </div>
    </Dialog>

    <Dialog v-model:visible="showReset" modal :header="`Temporary password for ${editing?.name}`" :style="{ width: '460px' }">
      <p class="text-sm text-slate-600 mb-3">They will be asked to choose their own password at next sign-in. The account is also unlocked.</p>
      <div class="space-y-3"><Field label="Temporary password" :error="errors.password"><Password v-model="pw.password" toggleMask inputId="reset-pw" /></Field><Field label="Confirm"><Password v-model="pw.password_confirmation" :feedback="false" toggleMask inputId="reset-pw2" /></Field></div>
      <div class="flex justify-end gap-2 mt-4"><Button label="Cancel" text severity="secondary" @click="showReset = false" /><Button label="Set password" :loading="busy" @click="reset" /></div>
    </Dialog>
  </div>
</template>
<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import Button from 'primevue/button'
import DataTable from 'primevue/datatable'
import Column from 'primevue/column'
import Tag from 'primevue/tag'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Password from 'primevue/password'
import Select from 'primevue/select'
import SelectButton from 'primevue/selectbutton'
import ToggleSwitch from 'primevue/toggleswitch'
import IconField from 'primevue/iconfield'
import InputIcon from 'primevue/inputicon'
import { useToast } from 'primevue/usetoast'
import EmptyState from '@/components/EmptyState.vue'
import Field from '@/components/Field.vue'
import AddressPicker from '@/components/AddressPicker.vue'
import PhotoInput from '@/components/PhotoInput.vue'
import FileManager from '@/components/FileManager.vue'
import { usePageMemory } from '@/utils/nav'
import http from '@/api/http'
import { useAuth } from '@/stores/auth'
import { date, dateTime, initials, today } from '@/utils/format'

const auth = useAuth(); const toast = useToast()
const docCategories = { identity: 'Identity document', certificate: 'Certificate' }
const rows = ref([]); const meta = ref({}); const loading = ref(false); const q = ref(''); const status = ref('')
const roles = ref([]); const rolesLoaded = ref(false)
const show = ref(false); const showReset = ref(false); const editing = ref(null); const busy = ref(false); const errors = ref({})
const form = reactive({}); const pw = reactive({ password: '', password_confirmation: '' })
const photoFile = ref(null); const photoRemoved = ref(false)
const newDocs = reactive({ identity: [], certificate: [] }); const pickers = {}
const showProfile = ref(false); const profile = ref(null); const profileLoading = ref(false)
const docs = ref([]); const docsLoading = ref(false)

const blankAddress = { province: null, district: null, local_level_code: null, ward_number: null, tole: '' }

const saved = usePageMemory('staff', () => ({ q: q.value, status: status.value, page: meta.value?.current_page }), (s) => { q.value = s.q; status.value = s.status })
let seq = 0 // only the newest answer is shown when searches overlap
async function load(page = 1) {
  loading.value = true; const my = ++seq
  try { const r = await http.get('/staff', { params: { page, q: q.value, status: status.value } }); if (my !== seq) return; rows.value = r.data; meta.value = r.meta || {} }
  catch (e) { toast.add({ severity: 'error', summary: 'Could not load staff', detail: e.message, life: 5000 }) }
  finally { if (my === seq) loading.value = false }
}
let t; function debounced() { clearTimeout(t); t = setTimeout(() => load(1), 300) }

async function loadDocs(id) {
  docsLoading.value = !docs.value.length
  try { docs.value = (await http.get(`/staff/${id}/documents`)).data || [] }
  catch (e) { toast.add({ severity: 'error', summary: 'Could not load files', detail: e.message, life: 4000 }) }
  finally { docsLoading.value = false }
}

function openForm(s = null) {
  editing.value = s; errors.value = {}; photoFile.value = null; photoRemoved.value = false
  newDocs.identity = []; newDocs.certificate = []
  Object.keys(form).forEach((k) => delete form[k])
  Object.assign(form, s
    ? { name: s.name, email: s.email, phone: s.phone || '', designation: s.designation || '', joining_date: s.joining_date || '', role: s.roles[0] || null, is_active: s.is_active,
        province: s.province || null, district: s.district || null, local_level_code: s.local_level_code || null, ward_number: s.ward_number ? Number(s.ward_number) : null, tole: s.tole || '' }
    : { name: '', email: '', phone: '', designation: '', joining_date: '', role: null, password: '', password_confirmation: '', is_active: true, ...blankAddress })
  docs.value = []
  if (s) loadDocs(s.id)
  show.value = true
}
function openReset(s) { editing.value = s; errors.value = {}; pw.password = ''; pw.password_confirmation = ''; showReset.value = true }

function pickDocs(cat, e) {
  const list = Array.from(e.target.files || []); e.target.value = ''
  if (list.length > 10) { toast.add({ severity: 'warn', summary: 'Choose up to 10 files at a time.', life: 3500 }); return }
  newDocs[cat] = list
}

async function save() {
  if (busy.value) return; busy.value = true; errors.value = {}
  let saved
  try {
    const body = { ...form }
    if (editing.value) { delete body.password; delete body.password_confirmation }
    const r = editing.value ? await http.put(`/staff/${editing.value.id}`, body) : await http.post('/staff', body)
    saved = r.data
    toast.add({ severity: 'success', summary: 'Saved', detail: r.message, life: 4000 })
  } catch (e) {
    errors.value = e.errors || {}
    if (!Object.keys(errors.value).length) toast.add({ severity: 'error', summary: 'Not saved', detail: e.message, life: 5000 })
    busy.value = false
    return
  }
  // Account is saved; photo and files follow. Failures here are reported but do not undo the account.
  const problems = []
  try {
    if (photoFile.value) { const f = new FormData(); f.append('photo', photoFile.value); await http.post(`/staff/${saved.id}/photo`, f) }
    else if (photoRemoved.value && editing.value?.photo_url) await http.delete(`/staff/${saved.id}/photo`)
  } catch (e) { problems.push('Photo: ' + (Object.values(e.errors || {})[0]?.[0] || e.message)) }
  if (!editing.value) {
    for (const cat of Object.keys(newDocs)) {
      if (!newDocs[cat].length) continue
      try { const f = new FormData(); f.append('category', cat); newDocs[cat].forEach((x) => f.append('files[]', x)); await http.post(`/staff/${saved.id}/documents`, f) }
      catch (e) { problems.push(docCategories[cat] + ': ' + (Object.values(e.errors || {})[0]?.[0] || e.message)) }
    }
  }
  if (problems.length) toast.add({ severity: 'warn', summary: 'Account saved, but some files were not', detail: problems.join(' '), life: 8000 })
  busy.value = false; show.value = false; load(meta.value.current_page || 1)
}

async function reset() {
  if (busy.value) return; busy.value = true; errors.value = {}
  try { const r = await http.put(`/staff/${editing.value.id}/password`, pw); toast.add({ severity: 'success', summary: 'Done', detail: r.message, life: 4000 }); showReset.value = false; load(meta.value.current_page || 1) }
  catch (e) { errors.value = e.errors || {}; if (!Object.keys(errors.value).length) toast.add({ severity: 'error', summary: 'Not saved', detail: e.message, life: 5000 }) }
  finally { busy.value = false }
}

async function openProfile(s) {
  profile.value = s; docs.value = []; showProfile.value = true; profileLoading.value = true
  loadDocs(s.id)
  try { profile.value = (await http.get(`/staff/${s.id}`)).data } catch { /* keep the list row */ } finally { profileLoading.value = false }
}
const profileFacts = computed(() => {
  const p = profile.value || {}
  return [
    { label: 'Staff ID', value: p.staff_code },
    { label: 'Contact number', value: p.phone },
    { label: 'Email (login)', value: p.email },
    { label: 'Joining date', value: p.joining_date ? date(p.joining_date) : '' },
    { label: 'Designation', value: p.designation },
    { label: 'Role', value: (p.roles || []).join(', ') },
    { label: 'Address', value: p.address_text },
    { label: 'Last sign-in', value: p.last_login_at ? dateTime(p.last_login_at) : 'Never' },
  ]
})
function editFromProfile() { const p = profile.value; showProfile.value = false; openForm(p) }
function resetFromProfile() { const p = profile.value; showProfile.value = false; openReset(p) }

onMounted(() => {
  load(saved.page || 1)
  if (auth.can('staff.manage', 'roles.manage')) http.get('/roles').then((r) => (roles.value = r.data.roles)).catch(() => {}).finally(() => (rolesLoaded.value = true))
  else rolesLoaded.value = true
})
</script>
