<!--
  - SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<!-- Board OcCatalogusBeheer (hydra admin-settings-tabs): the library
	     admin shell draws the title, the path and the Documentatie button,
	     then a tab strip. General holds the version card, data storage,
	     instance mode and the rights per group; each other tab holds one
	     part of the page. `lazyTabs` mounts only the open tab, and
	     `tabInFragment` keeps it in the address (#publishing). -->
	<CnAdminSettingsShell
		appId="opencatalogi"
		appName="OpenCatalogi"
		docUrl="https://docs.opencatalogi.nl"
		:appVersion="versionInfo.appVersion"
		:configuredVersion="versionInfo.configuredVersion"
		:isUpToDate="versionInfo.versionsMatch"
		:showUpdateButton="versionInfo.needsUpdate"
		look="board"
		:tabs="adminTabs"
		tabsVariant="underline"
		lazyTabs
		tabInFragment
		:showReimport="false">
		<template #actions>
			<NcButton
				variant="secondary"
				:disabled="importing"
				@click="manualImport(false)">
				<template #icon>
					<NcLoadingIcon v-if="importing" :size="20" />
					<Refresh v-else :size="20" />
				</template>
				{{
					versionInfo.needsUpdate
						? t('opencatalogi', 'Update configuration')
						: t('opencatalogi', 'Reimport configuration')
				}}
			</NcButton>

			<NcButton
				variant="primary"
				:disabled="importing"
				@click="manualImport(true)">
				<template #icon>
					<NcLoadingIcon v-if="importing" :size="20" />
					<Refresh v-else :size="20" />
				</template>
				{{ t('opencatalogi', 'Force import') }}
			</NcButton>
		</template>

		<!-- Import Results -->
		<div v-if="importResult" class="import-result">
			<NcNoteCard v-if="importResult.success" type="success">
				{{ importResult.message }}
			</NcNoteCard>
			<NcNoteCard v-else type="error">
				{{ importResult.message }}
			</NcNoteCard>
		</div>

		<NcSettingsSection
			:name="t('opencatalogi', 'Data storage')"
			:description="
				t('opencatalogi', 'Configure where to store your publication data')
			">
			<div v-if="!loading">
				<!-- Warning if OpenRegister is not installed -->
				<NcNoteCard v-if="!settings.openRegisters" type="warning">
					{{
						t(
							'opencatalogi',
							'Open Register is not installed. Please install it to use the Open Catalogi app with full functionality.',
						)
					}}
				</NcNoteCard>

				<!-- Register Selection -->
				<div class="register-selection">
					<h3>{{ t('opencatalogi', 'Register') }}</h3>
					<p>
						{{
							t(
								'opencatalogi',
								'Select the register to store all your publication data',
							)
						}}
					</p>

					<NcSelect
						v-model="selectedRegister"
						:options="registerOptions"
						:inputLabel="t('opencatalogi', 'Register')"
						:disabled="loading || !settings.openRegisters"
						@update:modelValue="handleRegisterChange" />
				</div>

				<!-- Warning if selected register has no schemas -->
				<NcNoteCard v-if="selectedRegister && !hasSchemas" type="warning">
					{{
						t(
							'opencatalogi',
							'The selected register has no schemas. Please create schemas in this register or select a different register.',
						)
					}}
				</NcNoteCard>

				<!-- Object Type Schema Configuration -->
				<div
					v-if="selectedRegister && hasSchemas"
					class="schema-configuration">
					<h3>{{ t('opencatalogi', 'Schema Configuration') }}</h3>
					<p>
						{{
							t(
								'opencatalogi',
								'Select which schema to use for each object type',
							)
						}}
					</p>

					<div
						v-for="objectType in settings.objectTypes"
						:key="objectType"
						class="object-type-section">
						<div class="object-type-header">
							<h4>{{ formatTitle(objectType) }}</h4>
						</div>

						<NcSelect
							v-model="configuration[objectType].schema"
							:options="computedSchemaOptions"
							:inputLabel="t('opencatalogi', 'Schema')"
							:disabled="loading" />
					</div>
				</div>

				<!-- Save Buttons -->
				<div class="button-container">
					<NcButton
						variant="primary"
						:disabled="
							loading || saving || !selectedRegister || !hasSchemas
						"
						@click="saveAll">
						<template #icon>
							<NcLoadingIcon v-if="saving" :size="20" />
							<Save v-else :size="20" />
						</template>
						{{ t('opencatalogi', 'Save Configuration') }}
					</NcButton>
				</div>
			</div>

			<!-- Loading State -->
			<NcLoadingIcon
				v-else
				class="loading-icon"
				:size="64"
				appearance="dark" />
		</NcSettingsSection>

		<NcSettingsSection
			id="section-instance-mode"
			:name="t('opencatalogi', 'Instance mode')"
			:description="
				t(
					'opencatalogi',
					'In staging nothing leaves this instance: every hand-over to the national index, PLOOI and federation partners is kept as a dry run, and the public pages answer only to signed-in users.',
				)
			">
			<InstanceModeSection />
		</NcSettingsSection>

		<NcSettingsSection
			id="section-capability-rights"
			:name="t('opencatalogi', 'Rights per group')"
			:description="
				t(
					'opencatalogi',
					'Which groups may do each of these tasks. Administrators may always do all of them; a right without a group is for administrators only.',
				)
			">
			<CapabilityRightsSection />
		</NcSettingsSection>

		<template #tab-publishing>
			<NcSettingsSection
				:name="t('opencatalogi', 'Publishing Options')"
				:description="
					t(
						'opencatalogi',
						'Configure automatic publishing behavior and interface preferences',
					)
				">
				<div v-if="!loading" class="publishing-options">
					<!-- Auto Publish Attachments -->
					<div class="option-section">
						<NcCheckboxRadioSwitch
							v-model="publishingOptions.autoPublishAttachments"
							:disabled="saving">
							{{ t('opencatalogi', 'Auto publish attachments') }}
						</NcCheckboxRadioSwitch>
						<p class="option-description">
							{{
								t(
									'opencatalogi',
									'When an object is published, automatically publish all its attachments as Nextcloud shares',
								)
							}}
						</p>
					</div>

					<!-- Auto Publish Objects -->
					<div class="option-section">
						<NcCheckboxRadioSwitch
							v-model="publishingOptions.autoPublishObjects"
							:disabled="saving">
							{{ t('opencatalogi', 'Auto publish objects') }}
						</NcCheckboxRadioSwitch>
						<p class="option-description">
							{{
								t(
									'opencatalogi',
									'When an object matching a catalog schema is created, automatically apply public read access via RBAC rules',
								)
							}}
						</p>
					</div>

					<!-- Review before publishing (publication-lifecycle-on-or REQ-PLC-001) -->
					<div class="option-section">
						<NcCheckboxRadioSwitch
							v-model="publishingOptions.publicationReviewRequired"
							:disabled="saving"
							data-testid="publication-review-required">
							{{ t('opencatalogi', 'Review publications before they are published') }}
						</NcCheckboxRadioSwitch>
						<p class="option-description">
							{{
								t(
									'opencatalogi',
									'When on, a draft has to be submitted and approved before it can be published. When off, an editor can publish a draft directly.',
								)
							}}
						</p>
					</div>

					<!-- Use Old Style Publishing View -->
					<div class="option-section">
						<NcCheckboxRadioSwitch
							v-model="publishingOptions.useOldStylePublishingView"
							:disabled="saving">
							{{ t('opencatalogi', 'Use old style publishing view') }}
						</NcCheckboxRadioSwitch>
						<p class="option-description">
							{{
								t(
									'opencatalogi',
									'Use the legacy publishing interface instead of the new interface',
								)
							}}
						</p>
					</div>

					<!-- Save Button for Publishing Options -->
					<div class="button-container">
						<NcButton
							variant="primary"
							:disabled="loading || saving"
							@click="savePublishingOptions">
							<template #icon>
								<NcLoadingIcon v-if="saving" :size="20" />
								<Save v-else :size="20" />
							</template>
							{{ t('opencatalogi', 'Save Publishing Options') }}
						</NcButton>
					</div>

					<!-- Languages offered to editors (publication-translations D6) -->
					<div class="option-section" data-testid="publication-languages">
						<NcSelect
							v-model="publicationLanguageSelection"
							:options="publicationLanguageChoices"
							:multiple="true"
							:inputLabel="t('opencatalogi', 'Languages offered to editors')"
							:disabled="savingPublicationLanguages" />
						<p class="option-description">
							{{
								t(
									'opencatalogi',
									'Editors can write the title, summary and description of a publication or catalogue in these languages. Dutch is the source language and is always offered.',
								)
							}}
						</p>
						<NcNoteCard v-if="publicationLanguagesError" type="error">
							{{ publicationLanguagesError }}
						</NcNoteCard>
						<div class="button-container">
							<NcButton
								variant="secondary"
								:disabled="savingPublicationLanguages"
								@click="savePublicationLanguages">
								<template #icon>
									<NcLoadingIcon v-if="savingPublicationLanguages" :size="20" />
									<Save v-else :size="20" />
								</template>
								{{ t('opencatalogi', 'Save languages') }}
							</NcButton>
						</div>
					</div>

					<!-- The groups that may lift an embargo (publication-schedule-guards REQ-PSG-002) -->
					<div class="option-section" data-testid="embargo-lift-groups">
						<NcTextField
							v-model="liftGroups.text"
							:label="t('opencatalogi', 'Groups that may lift an embargo')"
							:disabled="liftGroups.saving" />
						<p class="option-description">
							{{
								t(
									'opencatalogi',
									'Members of these groups may publish a publication before its publication date. They give a reason, and every lift is logged. Separate group ids with commas.',
								)
							}}
						</p>
						<NcNoteCard v-if="liftGroups.error" type="error">
							{{ liftGroups.error }}
						</NcNoteCard>
						<div class="button-container">
							<NcButton
								variant="secondary"
								:disabled="liftGroups.saving"
								@click="saveLiftGroups">
								<template #icon>
									<NcLoadingIcon v-if="liftGroups.saving" :size="20" />
									<Save v-else :size="20" />
								</template>
								{{ t('opencatalogi', 'Save') }}
							</NcButton>
						</div>
					</div>

					<!-- Public API cache time (REQ-PAC-003) -->
					<div class="option-section" data-testid="public-api-cache">
						<NcTextField
							v-model="publicCacheSeconds"
							type="number"
							min="0"
							max="3600"
							:label="t('opencatalogi', 'Public cache time (seconds)')"
							:disabled="savingPublicCache" />
						<p class="option-description">
							{{
								t(
									'opencatalogi',
									'How long a CDN or browser may keep an answer of the public API for a visitor without an account. A longer time gives faster answers and a longer wait before a change is visible. At most 3600 seconds; 0 switches caching off.',
								)
							}}
						</p>
						<NcNoteCard v-if="publicCacheError" type="error">
							{{ publicCacheError }}
						</NcNoteCard>
						<div class="button-container">
							<NcButton
								variant="secondary"
								:disabled="savingPublicCache"
								@click="savePublicCacheSeconds">
								<template #icon>
									<NcLoadingIcon v-if="savingPublicCache" :size="20" />
									<Save v-else :size="20" />
								</template>
								{{ t('opencatalogi', 'Save cache time') }}
							</NcButton>
						</div>
					</div>

					<!-- Websites that may call the public API from a browser (REQ-SCO-003) -->
					<div class="option-section" data-testid="cors-allowed-origins">
						<NcTextArea
							v-model="corsOrigins"
							:label="t('opencatalogi', 'Websites that may call the public API')"
							:disabled="savingCors"
							rows="4" />
						<p class="option-description">
							{{
								t(
									'opencatalogi',
									'One website per line, as scheme and host with an optional port and no path, for example https://www.example.nl. A browser on one of these websites may call the search and the other public endpoints. * allows every website.',
								)
							}}
						</p>
						<NcNoteCard v-if="corsError" type="error">
							{{ corsError }}
						</NcNoteCard>
						<div class="button-container">
							<NcButton
								variant="secondary"
								:disabled="savingCors"
								@click="saveCorsOrigins">
								<template #icon>
									<NcLoadingIcon v-if="savingCors" :size="20" />
									<Save v-else :size="20" />
								</template>
								{{ t('opencatalogi', 'Save websites') }}
							</NcButton>
						</div>
					</div>

					<!-- Search engine indexing (REQ-WAB-003) -->
					<div class="option-section" data-testid="search-indexing">
						<NcCheckboxRadioSwitch
							v-model="searchIndexingBlocked"
							:disabled="savingSearchIndexing">
							{{ t('opencatalogi', 'Keep this install out of search engines') }}
						</NcCheckboxRadioSwitch>
						<p class="option-description">
							{{
								t(
									'opencatalogi',
									'For an acceptance or test install. Every page answers with noindex and robots.txt disallows everything. The public side is still served.',
								)
							}}
						</p>
						<NcNoteCard v-if="searchIndexingError" type="error">
							{{ searchIndexingError }}
						</NcNoteCard>
						<div class="button-container">
							<NcButton
								variant="secondary"
								:disabled="savingSearchIndexing"
								@click="saveSearchIndexing">
								<template #icon>
									<NcLoadingIcon v-if="savingSearchIndexing" :size="20" />
									<Save v-else :size="20" />
								</template>
								{{ t('opencatalogi', 'Save search indexing') }}
							</NcButton>
						</div>
					</div>
				</div>

				<!-- Loading State -->
				<NcLoadingIcon
					v-else
					class="loading-icon"
					:size="64"
					appearance="dark" />
			</NcSettingsSection>

			<NcSettingsSection
				id="section-council-harvest"
				:name="t('opencatalogi', 'Council documents')"
				:description="
					t(
						'opencatalogi',
						'Read the public documents of the council from Notubiz or iBabs into the Raadsinformatie catalogue, every night. Runs through integriq.',
					)
				">
				<CouncilHarvest />
			</NcSettingsSection>
		</template>

		<template #tab-harvest>
			<NcSettingsSection
				id="section-woo-index"
				:name="t('opencatalogi', 'Woo-index harvester readiness')"
				:description="
					t(
						'opencatalogi',
						'Verify that the KOOP Woo-harvester can actually reach and ingest this instance, and track its Woo-index registration status',
					)
				">
				<div class="woo-readiness">
					<NcNoteCard v-if="wooReadinessError" type="error">
						{{ wooReadinessError }}
					</NcNoteCard>

					<div v-if="wooReadinessReport" class="woo-readiness-summary">
						<NcNoteCard
							:type="
								wooReadinessReport.verdict === 'ready'
									? 'success'
									: 'warning'
							">
							{{
								wooReadinessReport.verdict === 'ready'
									? t(
											'opencatalogi',
											'This instance is harvester-ready',
										)
									: t(
											'opencatalogi',
											'This instance is not yet harvester-ready',
										)
							}}
						</NcNoteCard>
						<p class="woo-readiness-meta">
							{{ t('opencatalogi', 'Last checked') }}:
							{{ formatCheckedAt(wooReadinessReport.checkedAt) }}
						</p>

						<ul class="woo-readiness-checks">
							<li
								v-for="check in wooReadinessReport.checks"
								:key="check.id"
								class="woo-readiness-check">
								<CheckCircle
									v-if="check.status === 'pass'"
									:size="20"
									fillColor="var(--color-success)" />
								<CloseCircle
									v-else-if="check.status === 'fail'"
									:size="20"
									fillColor="var(--color-error)" />
								<MinusCircle
									v-else
									:size="20"
									fillColor="var(--color-text-lighter)" />
								<div class="woo-readiness-check-body">
									<strong>{{ check.id }}</strong>
									<span
										v-if="check.reason"
										class="woo-readiness-check-reason">
										{{ remediationHint(check.reason) }}
									</span>
									<a
										v-if="
											check.id === 'robots-txt'
											&& check.status === 'fail'
										"
										href="#woo-root-rule"
										data-testid="woo-root-rule-link">
										{{
											t(
												'opencatalogi',
												'See the rules that serve robots.txt at the domain root.',
											)
										}}
									</a>
								</div>
							</li>
						</ul>
						<p
							v-if="wooReadinessReport.mapping"
							class="woo-readiness-mapping"
							data-testid="woo-readiness-mapping">
							{{ wooIndexMappingLine(wooReadinessReport.mapping) }}
						</p>
					</div>

					<p v-else-if="!wooReadinessRunning" class="woo-readiness-empty">
						{{ t('opencatalogi', 'No readiness check has been run yet.') }}
					</p>

					<div class="button-container">
						<NcButton
							variant="primary"
							:disabled="wooReadinessRunning"
							@click="runWooReadinessCheck">
							<template #icon>
								<NcLoadingIcon v-if="wooReadinessRunning" :size="20" />
								<Refresh v-else :size="20" />
							</template>
							{{ t('opencatalogi', 'Run check') }}
						</NcButton>
					</div>

					<WooIndexConnection />

					<RefusalGroundsSource />

					<RequestIntakeNotice />

					<OrganisationTypeProposal @hidden="$refs.categoryExplanations && $refs.categoryExplanations.load()" />

					<ActivatedOrganisations />

					<CategoryExplanations ref="categoryExplanations" />

					<ValueListOrder
						scheme="soortHandeling"
						:heading="t('opencatalogi', 'Order of the kinds of handling')" />

					<ValueListOrder
						scheme="documentsoorten"
						:heading="t('opencatalogi', 'Order of the document types')" />

					<DonlHarvestStatus />

					<DcatDefaultLicence />

					<DcatFeedValidation />

					<PublishRightsLine />

					<RecordHandover />

					<WooIncidents />

					<h3 class="woo-registration-heading">
						{{ t('opencatalogi', 'National delivery channels') }}
					</h3>
					<p class="option-description">
						{{
							t(
								'opencatalogi',
								'Choose the integriq source each national channel is sent through. Enter the source slug as integriq shows it.',
							)
						}}
					</p>

					<div class="woo-registration-fields" data-testid="channel-sources">
						<NcTextField
							v-for="channel in channelSourceFields"
							:key="channel.value"
							:modelValue="channelSources[channel.value]"
							:label="channel.label"
							:disabled="savingChannelSources"
							@update:modelValue="
								(v) => (channelSources[channel.value] = v)
							" />
					</div>

					<NcNoteCard v-if="channelSourcesError" type="error">
						{{ channelSourcesError }}
					</NcNoteCard>

					<div class="button-container">
						<NcButton
							variant="secondary"
							:disabled="savingChannelSources"
							@click="saveChannelSources">
							<template #icon>
								<NcLoadingIcon v-if="savingChannelSources" :size="20" />
								<Save v-else :size="20" />
							</template>
							{{ t('opencatalogi', 'Save channel sources') }}
						</NcButton>
					</div>
				</div>
			</NcSettingsSection>

			<NcSettingsSection
				id="section-publiccode-harvest"
				:name="t('opencatalogi', 'GitHub harvest')"
				:description="
					t(
						'opencatalogi',
						'Read every publiccode.yml on GitHub into the Componenten catalogue, every night.',
					)
				">
				<PubliccodeHarvest />
			</NcSettingsSection>

			<NcSettingsSection
				id="section-harvest-feeds"
				:name="t('opencatalogi', 'Harvest feeds')"
				:description="
					t(
						'opencatalogi',
						'Read DCAT catalogues of other organisations into a catalogue of this app, as draft publications. OpenRegister runs each feed.',
					)
				">
				<HarvestFeeds />
			</NcSettingsSection>
		</template>

		<template #tab-federation>
			<NcSettingsSection
				id="section-federation-sync"
				:name="t('opencatalogi', 'Federation sync')"
				:description="
					t(
						'opencatalogi',
						'Configure how often the app synchronizes with federation peers',
					)
				">
				<div v-if="!loadingSyncOptions" class="sync-options">
					<div class="option-section">
						<div class="sync-interval-row">
							<NcTextField
								v-model="syncOptions.intervalMinutes"
								type="number"
								:min="syncOptions.minMinutes"
								:max="syncOptions.maxMinutes"
								:label="t('opencatalogi', 'Sync interval (minutes)')"
								:disabled="savingSyncOptions" />
							<span
								:title="
									t(
										'opencatalogi',
										'Recommended: 60 minutes. Lower values are only useful for debugging or fast-moving networks and put unnecessary load on peer directories.',
									)
								"
								class="sync-interval-info"
								role="img"
								:aria-label="
									t(
										'opencatalogi',
										'Recommended: 60 minutes. Lower values are only useful for debugging or fast-moving networks and put unnecessary load on peer directories.',
									)
								">
								<InformationOutline :size="20" />
							</span>
						</div>
						<p class="option-description">
							{{
								t(
									'opencatalogi',
									'Allowed range: {min}–{max} minutes. Default: {default} minutes.',
									{
										min: syncOptions.minMinutes,
										max: syncOptions.maxMinutes,
										default: syncOptions.defaultMinutes,
									},
								)
							}}
						</p>
					</div>

					<div class="button-container sync-button-container">
						<NcButton
							variant="primary"
							:disabled="savingSyncOptions"
							@click="saveSyncOptions">
							<template #icon>
								<NcLoadingIcon v-if="savingSyncOptions" :size="20" />
								<Save v-else :size="20" />
							</template>
							{{ t('opencatalogi', 'Save sync options') }}
						</NcButton>

						<NcButton
							variant="secondary"
							:disabled="syncingDirectories"
							@click="syncDirectoriesNow">
							<template #icon>
								<NcLoadingIcon v-if="syncingDirectories" :size="20" />
								<Sync v-else :size="20" />
							</template>
							{{ t('opencatalogi', 'Sync directories now') }}
						</NcButton>
					</div>
				</div>

				<!-- Loading State -->
				<NcLoadingIcon
					v-else
					class="loading-icon"
					:size="64"
					appearance="dark" />

				<FederationBroadcastsView />
			</NcSettingsSection>
		</template>
	</CnAdminSettingsShell>
</template>

<script>
import { CnAdminSettingsShell } from '@conduction/nextcloud-vue'
// Every state-changing call below goes through @nextcloud/axios rather than a
// bare fetch(). It attaches the `requesttoken` header Nextcloud's
// SecurityMiddleware checks, which is what lets the settings write endpoints
// drop `@NoCSRFRequired` (see lib/Controller/SettingsController.php::update()).
// A bare fetch() sends no such header, so those endpoints had to be exempted
// from CSRF entirely — an admin-only, state-changing endpoint with CSRF off is
// forgeable from any page the admin happens to visit.
// axios also rejects on a non-2xx status, which the previous `await fetch(...)`
// calls did not check at all: a 403 or 500 was indistinguishable from a save.
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcLoadingIcon,
	NcNoteCard,
	NcSelect,
	NcSettingsSection,
	NcTextArea,
	NcTextField,
} from '@nextcloud/vue'
import { defineComponent } from 'vue'
import CheckCircle from 'vue-material-design-icons/CheckCircle.vue'
import CloseCircle from 'vue-material-design-icons/CloseCircle.vue'
import Save from 'vue-material-design-icons/ContentSave.vue'
import InformationOutline from 'vue-material-design-icons/InformationOutline.vue'
import MinusCircle from 'vue-material-design-icons/MinusCircle.vue'
import Refresh from 'vue-material-design-icons/Refresh.vue'
import Sync from 'vue-material-design-icons/Sync.vue'
import ActivatedOrganisations from './ActivatedOrganisations.vue'
import CapabilityRightsSection from './CapabilityRightsSection.vue'
import CategoryExplanations from './CategoryExplanations.vue'
import CouncilHarvest from './CouncilHarvest.vue'
import DcatDefaultLicence from './DcatDefaultLicence.vue'
import DcatFeedValidation from './DcatFeedValidation.vue'
import DonlHarvestStatus from './DonlHarvestStatus.vue'
import FederationBroadcastsView from './FederationBroadcastsView.vue'
import HarvestFeeds from './HarvestFeeds.vue'
import InstanceModeSection from './InstanceModeSection.vue'
import OrganisationTypeProposal from './OrganisationTypeProposal.vue'
import PubliccodeHarvest from './PubliccodeHarvest.vue'
import PublishRightsLine from './PublishRightsLine.vue'
import RecordHandover from './RecordHandover.vue'
import RefusalGroundsSource from './RefusalGroundsSource.vue'
import RequestIntakeNotice from './RequestIntakeNotice.vue'
import ValueListOrder from './ValueListOrder.vue'
import WooIncidents from './WooIncidents.vue'
import WooIndexConnection from './WooIndexConnection.vue'
import { remediationHintFor } from './remediationHints.js'
import {
	corsOriginLines,
	corsSaveRefusal,
	directorySyncCounts,
	directorySyncFailed,
	directorySyncFailure,
	liftGroupsPayload,
	liftGroupsText,
	postSyncInterval,
	publicationLanguageOptions,
	publicationLanguagesFrom,
	publicationLanguagesPayload,
	publishingOptionsFrom,
	publishingOptionsPayload,
	requestDirectorySync,
	syncIntervalSeconds,
} from './settingsRequests.js'
import {
	configuredSchema,
	hasSchemaObjects,
	schemaNamedLike,
	schemaOptionsOf,
} from './settingsSchemas.js'
import { adminTabs } from './settingsTabs.js'

import '@nextcloud/dialogs/style.css'

/** The directory sync interval the page shows until the stored one has loaded, in minutes. */
const DEFAULT_SYNC_OPTIONS = Object.freeze({
	intervalMinutes: 60,
	minMinutes: 15,
	maxMinutes: 1440,
	defaultMinutes: 60,
})

/**
 * Fetch the federation sync options.
 *
 * @return {Promise<object>} The parsed answer
 */
async function fetchSyncOptions() {
	const response = await fetch(
		'/index.php/apps/opencatalogi/api/settings/sync',
		{
			headers: { 'OCS-APIRequest': 'true' },
		},
	)
	return response.json()
}

/**
 * The sync options of a backend answer, in minutes.
 *
 * @param {object} data - The answer
 * @return {{intervalMinutes: number, minMinutes: number, maxMinutes: number, defaultMinutes: number}} The options
 */
function syncOptionsFrom(data) {
	return {
		intervalMinutes: Math.round(data.sync_interval_seconds / 60),
		minMinutes: Math.round(data.min_interval_seconds / 60),
		maxMinutes: Math.round(data.max_interval_seconds / 60),
		defaultMinutes: Math.round(data.default_interval_seconds / 60),
	}
}

/**
 * The settings to store: per object type the openregister source, the
 * selected register and the chosen schema (empty when none).
 *
 * @param {object} configuration - The per-type configuration
 * @param {string} registerId - The selected register
 * @return {object} The settings payload
 */
function settingsPayload(configuration, registerId) {
	const configToSave = {}
	Object.entries(configuration).forEach(([type, config]) => {
		// Always use openregister as source
		configToSave[`${type}_source`] = 'openregister'
		// Set the register ID for all object types
		configToSave[`${type}_register`] = registerId
		// Set the schema ID if selected
		configToSave[`${type}_schema`] = config.schema ? config.schema.value : ''
	})
	return configToSave
}

/**
 * @class Settings
 * @module Components
 * @package
 * @author Claude AI
 * @copyright 2023 Conduction
 * @license EUPL-1.2
 * @version 1.0.0
 * @see https://github.com/OpenCatalogi/opencatalogi
 *
 * Settings component for the Open Catalogi that allows users to configure
 * data storage options for different object types using Open Registers.
 *
 * @spec openspec/specs/admin-settings/spec.md
 */
export default defineComponent({
	name: 'Settings',
	components: {
		NcSettingsSection,
		NcNoteCard,
		NcSelect,
		NcTextArea,
		NcTextField,
		NcButton,
		NcLoadingIcon,
		NcCheckboxRadioSwitch,
		CnAdminSettingsShell,
		RequestIntakeNotice,
		Save,
		Refresh,
		Sync,
		CheckCircle,
		CloseCircle,
		MinusCircle,
		InformationOutline,
		InstanceModeSection,
		CapabilityRightsSection,
		PublishRightsLine,
		RecordHandover,
		RefusalGroundsSource,
		CategoryExplanations,
		OrganisationTypeProposal,
		ActivatedOrganisations,
		ValueListOrder,
		WooIndexConnection,
		WooIncidents,
		DcatDefaultLicence,
		DcatFeedValidation,
		DonlHarvestStatus,
		FederationBroadcastsView,
		PubliccodeHarvest,
		HarvestFeeds,
		CouncilHarvest,
	},

	/**
	 * Component data
	 *
	 * @return {object} Component data
	 */
	data() {
		return {
			loading: true,
			saving: false,
			loadingConfiguration: false,
			configurationResults: null,
			loadingVersionInfo: true,
			importing: false,
			settings: {
				objectTypes: [],
				openRegisters: false,
				availableRegisters: [],
				configuration: {},
			},

			selectedRegister: null,
			configuration: {},
			schemaOptions: [],
			publishingOptions: {
				autoPublishAttachments: false,
				autoPublishObjects: false,
				useOldStylePublishingView: false,
				publicationReviewRequired: true,
			},

			versionInfo: {
				appName: '',
				appVersion: '',
				configuredVersion: null,
				versionsMatch: false,
				needsUpdate: false,
			},

			importResult: null,
			wooReadinessReport: null,
			wooReadinessError: null,
			wooReadinessRunning: false,
			// National channel sources (REQ-WND-001): channel name to integriq source slug.
			channelSources: {
				'national-woo-index': '',
				'national-publication-platform': '',
				plooi: '',
			},

			savingChannelSources: false,
			channelSourcesError: '',
			// Public API cache time in seconds (REQ-PAC-003).
			publicCacheSeconds: '60',
			savingPublicCache: false,
			publicCacheError: '',
			liftGroups: { text: 'admin', saving: false, error: '' },
			// Languages offered to editors (publication-translations D6).
			publicationLanguages: ['nl', 'en'],
			savingPublicationLanguages: false,
			publicationLanguagesError: '',
			// Websites that may call the public API, one per line (REQ-SCO-003).
			corsOrigins: '*',
			savingCors: false,
			corsError: '',
			// Search engine indexing switch (REQ-WAB-003).
			searchIndexingBlocked: false,
			savingSearchIndexing: false,
			searchIndexingError: '',
			syncingDirectories: false,
			loadingSyncOptions: true,
			savingSyncOptions: false,
			syncOptions: { ...DEFAULT_SYNC_OPTIONS },
		}
	},

	computed: {
		/**
		 * The tab strip of the page: General, Publishing, Harvesting, Federation.
		 *
		 * @return {Array<{id: string, label: string}>} The tabs
		 * @spec openspec/changes/admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-page-splits-into-tabs
		 */
		adminTabs() {
			return adminTabs(this.t)
		},

		/**
		 * The language options of the editors' language select.
		 *
		 * @return {Array<{id: string, label: string, locked: boolean}>} The options
		 * @spec openspec/changes/archive/2026-11-24-publication-translations/design.md
		 */
		publicationLanguageChoices() {
			return publicationLanguageOptions(this.publicationLanguages, document.documentElement.lang || 'en')
		},

		/**
		 * The selected language options, read and written as tags.
		 *
		 * @spec openspec/changes/archive/2026-11-24-publication-translations/design.md
		 */
		publicationLanguageSelection: {
			/** @spec openspec/changes/archive/2026-11-24-publication-translations/design.md */
			get() {
				return this.publicationLanguageChoices.filter((option) => this.publicationLanguages.includes(option.id))
			},

			/**
			 * @param {Array<{id: string}>} options The selected options.
			 * @spec openspec/changes/archive/2026-11-24-publication-translations/design.md
			 */
			set(options) {
				this.publicationLanguages = publicationLanguagesPayload(options)
			},
		},

		/**
		 * The national channels a source can be set for, with their labels.
		 *
		 * @return {Array<object>} Array of {label, value}.
		 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-hand-over-to-a-national-channel-calls-the-gateway-with-a-real-source-req-wnd-001
		 */
		channelSourceFields() {
			return [
				{
					value: 'national-woo-index',
					label: this.t('opencatalogi', 'Woo index source'),
				},
				{
					value: 'national-publication-platform',
					label: this.t(
						'opencatalogi',
						'National publication platform source',
					),
				},
				{ value: 'plooi', label: this.t('opencatalogi', 'PLOOI source') },
			]
		},

		/**
		 * Generates options for register selection dropdown
		 *
		 * @return {Array<object>} Array of register options with label and value
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1 */
		registerOptions() {
			return this.settings.availableRegisters.map((register) => ({
				label: register.title,
				value: register.id.toString(),
			}))
		},

		/**
		 * Determines if the selected register has schemas
		 *
		 * @return {boolean} True if the selected register has schemas, false otherwise
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1 */
		hasSchemas() {
			if (!this.selectedRegister) return false

			const register = this.settings.availableRegisters.find(
				(r) => r.id.toString() === this.selectedRegister.value,
			)

			return hasSchemaEntries(register)
		},

		/**
		 * Returns all available schema options (no filtering for reuse)
		 *
		 * @return {Array<object>} Array of available schema options
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1 */
		computedSchemaOptions() {
			// Don't filter out used schemas - allow reuse of schemas across object types
			return this.schemaOptions
		},
	},

	/**
	 * Lifecycle hook that loads settings when component is created
	 */
	/** @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1 */
	async created() {
		await Promise.all([
			this.loadSettings(),
			this.loadVersionInfo(),
			this.loadWooReadiness(),
			this.loadSyncOptions(),
		])
	},

	methods: {
		/**
		 * Loads settings from the backend API and initializes the configuration
		 *
		 * @async
		 * @return {Promise<void>}
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1 */
		async loadSettings() {
			try {
				// Load main settings
				const response = await fetch(
					'/index.php/apps/opencatalogi/api/settings',
				)
				const data = await response.json()
				this.settings = data

				await this.loadPublishingOptions()

				// Initialize configuration object
				this.initializeConfiguration()

				// Find and select the Publication register if it exists
				this.autoSelectOpenCatalogiRegister()

				this.applyStoredConfiguration(data.configuration)

				this.loading = false
			} catch (error) {
				// eslint-disable-next-line no-console
				console.error('Failed to load settings:', error)
				this.loading = false
			}
		},

		/**
		 * Load the publishing options; an error answer keeps the current ones.
		 *
		 * @return {Promise<void>}
		 */
		async loadPublishingOptions() {
			const publishingResponse = await fetch(
				'/index.php/apps/opencatalogi/api/settings/publishing',
			)
			const publishingData = await publishingResponse.json()

			if (!publishingData.error) {
				this.publishingOptions = publishingOptionsFrom(publishingData)
			}
		},

		/**
		 * Take the channel sources, the public cache time and the websites that
		 * may call the public API from the stored configuration.
		 *
		 * @param {object|undefined} configuration - The stored configuration
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-24-publication-translations/design.md
		 * @spec openspec/changes/search-cors-on-every-public-endpoint/specs/cross-origin-api-access/spec.md#requirement-the-administrator-edits-the-list-of-allowed-websites-req-sco-003
		 */
		applyStoredConfiguration(configuration) {
			this.channelSources = {
				...this.channelSources,
				...this.parseChannelSources(
					configuration && configuration.channel_sources,
				),
			}

			if (
				configuration
				&& configuration.public_api_cache_seconds !== undefined
			) {
				this.publicCacheSeconds = String(
					configuration.public_api_cache_seconds,
				)
			}

			this.publicationLanguages = publicationLanguagesFrom(
				configuration && configuration.publication_languages,
			)

			this.liftGroups = {
				...this.liftGroups,
				text: liftGroupsText(
					configuration && configuration.publication_embargo_lift_groups,
				),
			}

			if (configuration && configuration.cors_allowed_origins !== undefined) {
				this.corsOrigins = corsOriginLines(configuration.cors_allowed_origins)
			}
			this.showStoredSearchIndexing(
				configuration && configuration.search_indexing,
			)
		},

		/**
		 * Initializes the configuration object based on existing settings
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1 */
		initializeConfiguration() {
			// Create empty configuration for each object type
			this.settings.objectTypes.forEach((type) => {
				this.initializeTypeConfiguration(type)
			})
		},

		/**
		 * Initialise one object type's configuration: empty, then the
		 * configured register selected when none is, then the configured
		 * schema.
		 *
		 * @param {string} type - The object type
		 * @return {void}
		 */
		initializeTypeConfiguration(type) {
			const { registerId, schemaId } = this.configuredTypeIds(type)

			this.configuration = {
				...this.configuration,
				[type]: {
					schema: null,
				},
			}

			// If we have existing configuration, use it to set the selected register
			if (registerId && !this.selectedRegister) {
				this.selectConfiguredRegister(registerId)
			}

			// If we have a schema configured, set it.
			if (schemaId && this.selectedRegister) {
				this.applyConfiguredSchema(type, schemaId)
			}
		},

		/**
		 * The register and schema ids stored for an object type, empty when
		 * none is stored.
		 *
		 * @param {string} type - The object type
		 * @return {{registerId: string, schemaId: string}} The ids
		 */
		configuredTypeIds(type) {
			return {
				registerId: this.settings.configuration[`${type}_register`] || '',
				schemaId: this.settings.configuration[`${type}_schema`] || '',
			}
		},

		/**
		 * Select the available register with the configured id.
		 *
		 * @param {string} registerId - The configured register id
		 * @return {void}
		 */
		selectConfiguredRegister(registerId) {
			const register = this.settings.availableRegisters.find(
				(r) => r.id.toString() === registerId,
			)
			if (register) {
				this.selectRegister(register)
			}
		},

		/**
		 * Make a register the selected one and load its schema options.
		 *
		 * @param {object} register - The register
		 * @return {void}
		 */
		selectRegister(register) {
			this.selectedRegister = {
				label: register.title,
				value: register.id.toString(),
			}
			this.updateSchemaOptions(register.id.toString())
		},

		/**
		 * Set an object type's configured schema, as the selected register
		 * lists it.
		 *
		 * @param {string} type - The object type
		 * @param {string} schemaId - The configured schema id
		 * @return {void}
		 */
		applyConfiguredSchema(type, schemaId) {
			const register = this.settings.availableRegisters.find(
				(r) => r.id.toString() === this.selectedRegister.value,
			)
			if (register && Array.isArray(register.schemas)) {
				this.setTypeSchema(type, configuredSchema(register.schemas, schemaId))
			}
		},

		/**
		 * Set the schema of an object type's configuration.
		 *
		 * @param {string} type - The object type
		 * @param {{id: string|number, title: string}} schema - The schema
		 * @return {void}
		 */
		setTypeSchema(type, schema) {
			this.configuration = {
				...this.configuration,
				[type]: {
					...this.configuration[type],
					schema: {
						label: schema.title,
						value: schema.id.toString(),
					},
				},
			}
		},

		/**
		 * Automatically selects the opencatalogi register if it exists
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1 */
		autoSelectOpenCatalogiRegister() {
			// Look for a register with "opencatalogi" in the name.
			const opencatalogiRegister = this.settings.availableRegisters.find(
				(register) => register.title.toLowerCase().includes('publication'),
			)

			if (opencatalogiRegister) {
				this.selectRegisterWithSchemas(opencatalogiRegister)
			} else if (
				this.settings.availableRegisters.length > 0
				&& !this.selectedRegister
			) {
				// If no Open Catalogi register but we have registers, select the first one.
				this.selectRegisterWithSchemas(this.settings.availableRegisters[0])
			}
		},

		/**
		 * Select a register and, when it lists schema objects, the schemas
		 * named like the object types.
		 *
		 * @param {object} register - The register
		 * @return {void}
		 */
		selectRegisterWithSchemas(register) {
			this.selectRegister(register)

			// Only try to auto-select schemas if the register has schema objects.
			if (hasSchemaObjects(register.schemas)) {
				this.autoSelectMatchingSchemas(register)
			}
		},

		/**
		 * Auto-selects schemas that match object type names
		 *
		 * @param {object} register - The selected register object
		 */
		/**
		 * @param register
		 * @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1
		 */
		autoSelectMatchingSchemas(register) {
			// Only proceed if register has schemas array
			if (!register || !Array.isArray(register.schemas)) {
				return
			}

			this.settings.objectTypes.forEach((type) => {
				// Look for a schema with the same name as the object type
				const matchingSchema = schemaNamedLike(register.schemas, type)
				if (matchingSchema) {
					this.setTypeSchema(type, matchingSchema)
				}
			})
		},

		/**
		 * Updates schema options based on the selected register
		 *
		 * @param {string} registerId - The ID of the selected register
		 */
		/**
		 * @param registerId
		 * @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1
		 */
		updateSchemaOptions(registerId) {
			const register = this.settings.availableRegisters.find(
				(r) => r.id.toString() === registerId,
			)
			this.schemaOptions =
				register && Array.isArray(register.schemas)
					? schemaOptionsOf(register.schemas)
					: []
		},

		/**
		 * Formats an object type string to title case
		 *
		 * @param {string} objectType - The object type to format
		 * @return {string} The formatted title
		 */
		/**
		 * @param objectType
		 * @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1
		 */
		formatTitle(objectType) {
			return objectType.charAt(0).toUpperCase() + objectType.slice(1)
		},

		/**
		 * Handles register change event
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1 */
		handleRegisterChange() {
			if (!this.selectedRegister) {
				return
			}

			// Update schema options for the new register
			this.updateSchemaOptions(this.selectedRegister.value)

			// Reset all schema selections
			this.settings.objectTypes.forEach((type) => {
				this.clearTypeSchema(type)
			})

			// Auto-select matching schemas when the register lists schema objects.
			const register = this.settings.availableRegisters.find(
				(r) => r.id.toString() === this.selectedRegister.value,
			)
			if (register && hasSchemaObjects(register.schemas)) {
				this.autoSelectMatchingSchemas(register)
			}
		},

		/**
		 * Clear the schema of an object type's configuration.
		 *
		 * @param {string} type - The object type
		 * @return {void}
		 */
		clearTypeSchema(type) {
			this.configuration = {
				...this.configuration,
				[type]: {
					...this.configuration[type],
					schema: null,
				},
			}
		},

		/**
		 * Saves all configuration settings to the backend
		 *
		 * @async
		 * @return {Promise<void>}
		 */
		/**
		 * @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1
		 * @spec openspec/changes/admin-settings/tasks.md#11-frontend--adminrootvue-and-settingsvue
		 */
		async saveAll() {
			if (!this.selectedRegister || !this.hasSchemas) {
				return
			}

			this.saving = true
			try {
				const configToSave = settingsPayload(
					this.configuration,
					this.selectedRegister.value,
				)

				// Send configuration to backend. PUT is the canonical settings
				// write (`settings#update`); POST remains only as a legacy alias.
				await axios.put(
					generateUrl('/apps/opencatalogi/api/settings'),
					configToSave,
				)
			} catch (error) {
				// eslint-disable-next-line no-console
				console.error('Failed to save settings:', error)
				showError(this.t('opencatalogi', 'Failed to save settings'))
			} finally {
				this.saving = false
			}
		},

		/**
		 * Loads configuration from the backend API
		 *
		 * @async
		 * @return {Promise<void>}
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1 */
		async loadConfiguration() {
			this.loadingConfiguration = true
			this.configurationResults = null

			try {
				const data = await fetchJson(
					'/index.php/apps/opencatalogi/api/settings/load',
				)
				await this.applyLoadedConfiguration(data)
			} catch (error) {
				this.configurationResults = configurationFailure(error)
			} finally {
				this.loadingConfiguration = false
			}
		},

		/**
		 * Show the outcome of a configuration load, reloading the settings
		 * after a success.
		 *
		 * @param {object} data The load endpoint's answer.
		 * @return {Promise<void>}
		 */
		async applyLoadedConfiguration(data) {
			if (data.error) {
				this.configurationResults = { error: data.error }
				return
			}
			this.configurationResults = { success: true }
			// Reload settings to reflect any changes
			await this.loadSettings()
		},

		/**
		 * Saves publishing options to the backend
		 *
		 * @async
		 * @return {Promise<void>}
		 */
		/**
		 * @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1
		 * @spec openspec/changes/admin-settings/tasks.md#11-frontend--adminrootvue-and-settingsvue
		 */
		async savePublishingOptions() {
			this.saving = true
			try {
				// Send configuration to backend using the dedicated publishing options endpoint
				const response = await axios.post(
					generateUrl('/apps/opencatalogi/api/settings/publishing'),
					publishingOptionsPayload(this.publishingOptions),
				)

				const result = response.data

				if (result.error) {
					// eslint-disable-next-line no-console
					console.error('Failed to save publishing options:', result.error)
					showError(this.t('opencatalogi', 'Failed to save settings'))
				} else {
					// Update local state with the response from the backend
					this.publishingOptions = publishingOptionsFrom(result)
				}
			} catch (error) {
				// eslint-disable-next-line no-console
				console.error('Failed to save publishing options:', error)
				showError(this.t('opencatalogi', 'Failed to save settings'))
			} finally {
				this.saving = false
			}
		},

		/**
		 * Loads version information from the backend
		 *
		 * @async
		 * @return {Promise<void>}
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1 */
		async loadVersionInfo() {
			try {
				const data = await fetchJson(
					'/index.php/apps/opencatalogi/api/settings/version',
				)

				this.applyVersionInfo(data)

				this.loadingVersionInfo = false
			} catch (error) {
				// eslint-disable-next-line no-console
				console.error('Failed to load version info:', error)
				this.loadingVersionInfo = false
			}
		},

		/**
		 * Keep the version info the server sent, or log its error.
		 *
		 * @param {object} data The version endpoint's answer.
		 * @return {void}
		 */
		applyVersionInfo(data) {
			if (!data.error) {
				this.versionInfo = data
			} else {
				// eslint-disable-next-line no-console
				console.error('Failed to load version info:', data.error)
			}
		},

		/**
		 * Manually trigger configuration import
		 *
		 * @param {boolean} force Whether to force the import
		 * @async
		 * @return {Promise<void>}
		 */
		/**
		 * @param force
		 * @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-1
		 */
		async manualImport(force = false) {
			this.importing = true
			this.importResult = null

			try {
				const result = await requestImport(force)
				this.importResult = result

				await this.reloadAfterImport(result)
			} catch (error) {
				// eslint-disable-next-line no-console
				console.error('Failed to perform manual import:', error)
				this.importResult = importFailure(error)
			} finally {
				this.importing = false
			}
		},

		/**
		 * After a successful import, update the version info and reload the
		 * settings.
		 *
		 * @param {{success: boolean}} result The import result.
		 * @return {Promise<void>}
		 */
		async reloadAfterImport(result) {
			// If successful, update version info and reload settings
			if (result.success) {
				await Promise.all([this.loadVersionInfo(), this.loadSettings()])
			}
		},

		/**
		 * The one line saying where the Woo-index fields come from (REQ-WIM-004).
		 *
		 * @param {{source: string, refusal: ?{code: string, reason: string}}} mapping The report's `mapping`.
		 * @return {string} The line.
		 * @spec openspec/changes/archive/2026-11-25-woo-index-fields-from-the-mapping/specs/woo-compliance/spec.md#requirement-the-administrator-sees-where-the-fields-come-from-req-wim-004
		 */
		wooIndexMappingLine(mapping) {
			const line = mapping.source === 'integriq'
				? t('opencatalogi', 'Woo-index fields from integriq mapping woo-index-publication')
				: t('opencatalogi', 'Woo-index fields built in')
			if (!mapping.refusal) {
				return line
			}
			return t('opencatalogi', '{line} (integriq refused: {code}, {reason})', { line, code: mapping.refusal.code, reason: mapping.refusal.reason })
		},

		/**
		 * Loads the last persisted Woo-index harvester-readiness report.
		 *
		 * Read-only — performs no outbound checks itself (WOO-HR-002).
		 *
		 * @async
		 * @return {Promise<void>}
		 */
		/** @spec openspec/changes/woo-index-harvester-readiness/specs/woo-compliance/spec.md (Requirement: Readiness report is persisted and retrievable (WOO-HR-002)) */
		async loadWooReadiness() {
			try {
				const response = await fetch(
					'/index.php/apps/opencatalogi/api/woo/readiness',
				)
				const data = await response.json()
				this.wooReadinessReport = data.report || null
			} catch (error) {
				// eslint-disable-next-line no-console
				console.error('Failed to load Woo readiness report:', error)
			}
		},

		/**
		 * Triggers a fresh Woo-index harvester-readiness self-check run.
		 *
		 * @async
		 * @return {Promise<void>}
		 */
		/** @spec openspec/changes/woo-index-harvester-readiness/specs/woo-compliance/spec.md (Requirement: Harvester-readiness self-check validates the deployed public WOO surface (WOO-HR-001)) */
		async runWooReadinessCheck() {
			this.wooReadinessRunning = true
			this.wooReadinessError = null

			try {
				const response = await axios.post(
					generateUrl('/apps/opencatalogi/api/woo/readiness/run'),
				)

				this.wooReadinessReport = response.data
			} catch (error) {
				this.applyReadinessFailure(error)
			} finally {
				this.wooReadinessRunning = false
			}
		},

		/**
		 * Show why the readiness check failed: the server's refusal, or a
		 * logged generic failure when there is no answer body.
		 *
		 * @param {Error} error - The rejection
		 * @return {void}
		 */
		applyReadinessFailure(error) {
			// axios rejects on a non-2xx status, so the 409 `not-configured`
			// branch that used to sit behind `if (!response.ok)` lives here
			// now. The error body is still the server's JSON payload.
			const data = error.response?.data
			if (data !== undefined) {
				this.wooReadinessError = this.readinessRefusal(data)
				return
			}

			// eslint-disable-next-line no-console
			console.error('Failed to run Woo readiness check:', error)
			this.wooReadinessError = this.t('opencatalogi', 'Readiness check failed.')
		},

		/**
		 * The message of a refused readiness check: the not-configured hint,
		 * else the server's error, else a generic failure.
		 *
		 * @param {object} data - The refusal body
		 * @return {string} The message
		 */
		readinessRefusal(data) {
			if (data.error === 'not-configured') {
				return this.t(
					'opencatalogi',
					'No Woo-enabled catalog is configured yet — enable Woo sitemaps on a catalog first.',
				)
			}
			return data.error || this.t('opencatalogi', 'Readiness check failed.')
		},

		/**
		 * Reads the stored channel-to-source map.
		 *
		 * @param {string} value The stored JSON.
		 * @return {object} Channel name to source slug.
		 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-hand-over-to-a-national-channel-calls-the-gateway-with-a-real-source-req-wnd-001
		 */
		parseChannelSources(value) {
			try {
				const parsed = JSON.parse(value || '{}')
				return parsed && typeof parsed === 'object' ? parsed : {}
			} catch {
				return {}
			}
		},

		/**
		 * Saves how long the public API answers may be cached; 0 switches the
		 * public cache headers off. The server stores what it accepted, which
		 * is shown back.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/operations-public-api-cache-headers/specs/public-api-caching/spec.md#requirement-the-administrator-sets-the-cache-time-req-pac-003
		 */
		async savePublicCacheSeconds() {
			this.savingPublicCache = true
			this.publicCacheError = ''

			try {
				const response = await putSettings({ public_api_cache_seconds: this.publicCacheSeconds })
				this.showStoredCacheSeconds(response)
			} catch {
				this.publicCacheError = this.t(
					'opencatalogi',
					'The cache time could not be saved. Try again.',
				)
			} finally {
				this.savingPublicCache = false
			}
		},

		/**
		 * Saves the languages offered to editors. The server stores Dutch first
		 * and drops what is not a language tag; what it stored is shown back.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-24-publication-translations/design.md
		 */
		async savePublicationLanguages() {
			this.savingPublicationLanguages = true
			this.publicationLanguagesError = ''

			try {
				const response = await putSettings({ publication_languages: this.publicationLanguages })
				const stored = response.data && response.data.publication_languages
				if (stored !== undefined) {
					this.publicationLanguages = publicationLanguagesFrom(stored)
				}
			} catch {
				this.publicationLanguagesError = this.t(
					'opencatalogi',
					'The languages could not be saved. Try again.',
				)
			} finally {
				this.savingPublicationLanguages = false
			}
		},

		/**
		 * Saves the groups that may lift an embargo. The server stores each
		 * group id once and keeps `admin` when the list is empty; what it stored
		 * is shown back.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/publication-schedule-guards/tasks.md#task-2.1
		 */
		async saveLiftGroups() {
			this.liftGroups.saving = true
			this.liftGroups.error = ''

			try {
				const response = await putSettings({
					publication_embargo_lift_groups: liftGroupsPayload(
						this.liftGroups.text,
					),
				})
				const stored =
					response.data && response.data.publication_embargo_lift_groups
				if (stored !== undefined) {
					this.liftGroups.text = liftGroupsText(stored)
				}
			} catch {
				this.liftGroups.error = this.t(
					'opencatalogi',
					'The groups could not be saved. Try again.',
				)
			} finally {
				this.liftGroups.saving = false
			}
		},

		/**
		 * Saves the websites that may call the public API from a browser. The
		 * server refuses a line that is not a bare origin and names it; what it
		 * stored is shown back.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/search-cors-on-every-public-endpoint/specs/cross-origin-api-access/spec.md#requirement-the-administrator-edits-the-list-of-allowed-websites-req-sco-003
		 */
		async saveCorsOrigins() {
			this.savingCors = true
			this.corsError = ''

			try {
				const response = await putSettings({ cors_allowed_origins: this.corsOrigins })
				const stored = response && response.data && response.data.cors_allowed_origins
				if (stored !== undefined) {
					this.corsOrigins = corsOriginLines(stored)
				}
			} catch (error) {
				this.corsError = corsSaveRefusal(error)
					|| this.t('opencatalogi', 'The websites could not be saved. Try again.')
			} finally {
				this.savingCors = false
			}
		},

		/**
		 * Show the cache time the server stored, when it sent one back.
		 *
		 * @param {object} response The save response.
		 * @return {void}
		 */
		showStoredCacheSeconds(response) {
			const stored = response.data && response.data.public_api_cache_seconds
			if (stored !== undefined) {
				this.publicCacheSeconds = String(stored)
			}
		},

		/**
		 * Saves whether this install is kept out of search engines. The
		 * server stores `blocked` or `allowed`, which is shown back.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-25-woo-access-boundary-hardening/specs/woo-compliance/spec.md
		 */
		async saveSearchIndexing() {
			this.savingSearchIndexing = true
			this.searchIndexingError = ''

			try {
				const response = await putSettings({
					search_indexing: this.searchIndexingBlocked ? 'blocked' : 'allowed',
				})
				this.showStoredSearchIndexing(
					response.data && response.data.search_indexing,
				)
			} catch {
				this.searchIndexingError = this.t(
					'opencatalogi',
					'The search indexing setting could not be saved. Try again.',
				)
			} finally {
				this.savingSearchIndexing = false
			}
		},

		/**
		 * Shows the search indexing value the server stored, when it sent one.
		 *
		 * @param {string|undefined} stored `blocked`, `allowed`, or undefined when absent.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-25-woo-access-boundary-hardening/specs/woo-compliance/spec.md
		 */
		showStoredSearchIndexing(stored) {
			if (stored !== undefined) {
				this.searchIndexingBlocked = stored === 'blocked'
			}
		},

		/**
		 * Saves which integriq source each national channel is sent through.
		 *
		 * @async
		 * @return {Promise<void>}
		 * @spec openspec/specs/woo-compliance/spec.md#requirement-a-hand-over-to-a-national-channel-calls-the-gateway-with-a-real-source-req-wnd-001
		 */
		async saveChannelSources() {
			this.savingChannelSources = true
			this.channelSourcesError = ''

			try {
				await putSettings({ channel_sources: { ...this.channelSources } })
			} catch {
				this.channelSourcesError = this.t(
					'opencatalogi',
					'The channel sources could not be saved. Try again.',
				)
			} finally {
				this.savingChannelSources = false
			}
		},

		/**
		 * Formats a readiness report's `checkedAt` ISO timestamp for display.
		 *
		 * @param {string} checkedAt ISO 8601 timestamp.
		 * @return {string} A locale-formatted date/time string.
		 */
		/**
		 * @param checkedAt
		 * @spec exclude Display-formatting helper; no independent domain behavior.
		 */
		formatCheckedAt(checkedAt) {
			if (!checkedAt) {
				return ''
			}
			try {
				return new Date(checkedAt).toLocaleString()
			} catch (error) {
				return checkedAt
			}
		},

		/**
		 * Maps a check's machine-readable failure/skip reason to a short remediation hint.
		 *
		 * @param {string} reason The machine-readable reason code.
		 * @return {string} A human-readable remediation hint.
		 */
		/**
		 * @param reason
		 * @spec exclude Display-copy lookup; no independent domain behavior.
		 */
		remediationHint(reason) {
			return remediationHintFor(reason, this.t)
		},

		/**
		 * Loads the current federation sync options (interval + bounds) from the backend.
		 *
		 * @async
		 * @return {Promise<void>}
		 */
		/** @spec openspec/specs/admin-settings/spec.md */
		async loadSyncOptions() {
			this.loadingSyncOptions = true
			try {
				const data = await fetchSyncOptions()

				if (!data.error) {
					this.syncOptions = syncOptionsFrom(data)
				}
			} catch (error) {
				// eslint-disable-next-line no-console
				console.error('Failed to load sync options:', error)
			} finally {
				this.loadingSyncOptions = false
			}
		},

		/**
		 * Persist the federation sync interval. The backend clamps the value to
		 * [MIN, MAX] server-side, so a user-typed out-of-range number cannot
		 * disable the guard.
		 *
		 * @async
		 * @return {Promise<void>}
		 */
		/** @spec openspec/specs/admin-settings/spec.md */
		async saveSyncOptions() {
			this.savingSyncOptions = true
			try {
				const data = await postSyncInterval(
					syncIntervalSeconds(this.syncOptions),
				)
				this.reportSavedSyncOptions(data)
			} catch (error) {
				// eslint-disable-next-line no-console
				console.error('Failed to save sync options:', error)
				showError(this.t('opencatalogi', 'Failed to save sync options'))
			} finally {
				this.savingSyncOptions = false
			}
		},

		/**
		 * Show the outcome of a sync options save, taking over the interval
		 * the backend persisted.
		 *
		 * @param {object} data - The parsed answer
		 * @return {void}
		 */
		reportSavedSyncOptions(data) {
			if (data.error) {
				showError(
					this.t('opencatalogi', 'Failed to save sync options')
						+ ': '
						+ data.error,
				)
				return
			}

			// Reflect the post-clamp value the backend actually persisted.
			this.syncOptions.intervalMinutes = Math.round(
				data.sync_interval_seconds / 60,
			)
			showSuccess(this.t('opencatalogi', 'Sync options saved'))
		},

		/**
		 * Manually trigger a synchronization of all known federation directories.
		 *
		 * Hits the existing admin-only `POST /api/listings/sync` endpoint which
		 * routes to `DirectoryService::doCronSync()` when no id is provided.
		 *
		 * @async
		 * @return {Promise<void>}
		 */
		/** @spec openspec/specs/admin-settings/spec.md */
		async syncDirectoriesNow() {
			this.syncingDirectories = true
			try {
				const { response, data } = await requestDirectorySync()
				this.reportDirectorySync(response, data)
			} catch (error) {
				// eslint-disable-next-line no-console
				console.error('Failed to synchronize directories:', error)
				showError(
					this.t('opencatalogi', 'Failed to synchronize directories')
						+ ': '
						+ error.message,
				)
			} finally {
				this.syncingDirectories = false
			}
		},

		/**
		 * Show the outcome of a directory sync: the failure detail, or how
		 * many directories synchronized.
		 *
		 * @param {Response} response - The response
		 * @param {object} data - The parsed answer
		 * @return {void}
		 */
		reportDirectorySync(response, data) {
			if (directorySyncFailed(response, data)) {
				showError(
					this.t('opencatalogi', 'Failed to synchronize directories')
						+ ': '
						+ directorySyncFailure(response, data),
				)
				return
			}

			showSuccess(
				this.t(
					'opencatalogi',
					'Directories synchronized: {synced} of {total} succeeded, {failed} failed',
					directorySyncCounts(data),
				),
			)
		},
	},
})

/**
 * GET a settings endpoint and parse its JSON body.
 *
 * @param {string} url The endpoint.
 * @return {Promise<object>} The body.
 */
async function fetchJson(url) {
	const response = await fetch(url)
	return response.json()
}

/**
 * Save part of the app settings.
 *
 * @param {object} payload The settings to save.
 * @return {Promise<object>} The response.
 */
function putSettings(payload) {
	return axios.put(generateUrl('/apps/opencatalogi/api/settings'), payload)
}

/**
 * Run the configuration import.
 *
 * @param {boolean} force Whether to force the import.
 * @return {Promise<object>} The import result.
 */
async function requestImport(force) {
	const response = await axios.post(
		generateUrl('/apps/opencatalogi/api/settings/import'),
		{ force },
	)
	return response.data
}

/**
 * The configuration result shown when the load request failed.
 *
 * @param {Error} error The request error.
 * @return {{error: string}} The result.
 */
function configurationFailure(error) {
	return {
		error: 'Failed to load configuration: ' + error.message,
	}
}

/**
 * The import result shown when the import request failed.
 *
 * @param {Error} error The request error.
 * @return {{success: boolean, message: string}} The result.
 */
function importFailure(error) {
	return {
		success: false,
		message: 'Import failed: ' + error.message,
	}
}

/**
 * Whether a register has schemas: a non-empty list of schema ids or of schema
 * objects with an id.
 *
 * @param {object|undefined} register The register.
 * @return {boolean} True when it has schemas.
 */
function hasSchemaEntries(register) {
	// Check if register has schemas - accept both array of IDs or array of schema objects.
	if (!register || !Array.isArray(register.schemas)) {
		return false
	}
	// Accept either array of integers (schema IDs) or array of schema objects.
	return register.schemas.length > 0 && register.schemas.some(isSchemaEntry)
}

/**
 * Whether a register's schema entry is a schema id or a schema object with an id.
 *
 * @param {number|object|null} schema The entry.
 * @return {boolean} True for a schema.
 */
function isSchemaEntry(schema) {
	return (
		typeof schema === 'number'
		|| Boolean(schema && typeof schema === 'object' && schema.id)
	)
}
</script>

<style scoped>
.load-configuration {
	margin-bottom: 2rem;
}

.configuration-results {
	margin-top: 1rem;
}

.register-selection {
	margin-bottom: 2rem;
	max-width: 400px;
}

.schema-configuration {
	margin-top: 2rem;
}

.object-type-section {
	margin-bottom: 1.5rem;
	display: flex;
	align-items: center;
	gap: 1rem;
}

.object-type-header {
	min-width: 150px;
}

.button-container {
	margin-top: 2rem;
}

.loading-icon {
	display: flex;
	justify-content: center;
	margin: 2rem 0;
}

.publishing-options {
	max-width: 600px;
}

.sync-options {
	max-width: 600px;
}

.sync-interval-row {
	display: flex;
	align-items: flex-end;
	gap: 8px;
	max-width: 400px;
}

.sync-interval-info {
	display: inline-flex;
	align-items: center;
	color: var(--color-text-maxcontrast);
	padding-bottom: 6px;
	cursor: help;
}

.sync-button-container {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.option-section {
	margin-bottom: 1.5rem;
	padding: 1rem 0;
	border-bottom: 1px solid var(--color-border);
}

.option-section:last-child {
	border-bottom: none;
}

.option-description {
	margin-top: 0.5rem;
	color: var(--color-text-lighter);
	font-size: 0.9rem;
	line-height: 1.4;
}

.import-result {
	margin-top: 1rem;
}

.woo-readiness {
	max-width: 700px;
}

.woo-readiness-meta {
	margin: 0.5rem 0 1rem;
	color: var(--color-text-lighter);
	font-size: 0.9rem;
}

.woo-readiness-checks {
	list-style: none;
	margin: 0 0 1rem;
	padding: 0;
}

.woo-readiness-check {
	display: flex;
	align-items: flex-start;
	gap: 0.5rem;
	padding: 0.5rem 0;
	border-bottom: 1px solid var(--color-border);
}

.woo-readiness-check:last-child {
	border-bottom: none;
}

.woo-readiness-check-body {
	display: flex;
	flex-direction: column;
}

.woo-readiness-check-reason {
	color: var(--color-text-lighter);
	font-size: 0.85rem;
}

.woo-readiness-empty {
	color: var(--color-text-lighter);
	margin-bottom: 1rem;
}

.woo-registration-heading {
	margin-top: 2rem;
}

.woo-registration-fields {
	display: flex;
	flex-direction: column;
	gap: 1rem;
	max-width: 400px;
	margin: 1rem 0;
}
</style>
