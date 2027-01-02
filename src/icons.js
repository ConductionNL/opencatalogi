// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Icon registry for opencatalogi (ADR-077 semantic icon vocabulary).
//
// CnAppNav, CnIcon, CnIndexPage / CnDetailPage headers and empty states resolve
// an `icon` by PascalCase name through the registry that `registerIcons()`
// populates. A name that is not registered renders NO icon in the navigation —
// not a fallback glyph — so this file must cover every `icon` the manifests and
// register files name. Keep it in sync when you add a menu entry.
//
// Generated from the app's own manifests; every name is verified to exist in
// vue-material-design-icons.

import AccountGroup from 'vue-material-design-icons/AccountGroup.vue'
import AlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import AlertOutline from 'vue-material-design-icons/AlertOutline.vue'
import ArchiveOutline from 'vue-material-design-icons/ArchiveOutline.vue'
import ArrowLeft from 'vue-material-design-icons/ArrowLeft.vue'
import BookOpenPageVariantOutline from 'vue-material-design-icons/BookOpenPageVariantOutline.vue'
import BookOpenVariant from 'vue-material-design-icons/BookOpenVariant.vue'
import BookOpenVariantOutline from 'vue-material-design-icons/BookOpenVariantOutline.vue'
import Bookshelf from 'vue-material-design-icons/Bookshelf.vue'
import Bullhorn from 'vue-material-design-icons/Bullhorn.vue'
import CalendarClock from 'vue-material-design-icons/CalendarClock.vue'
import CalendarWeek from 'vue-material-design-icons/CalendarWeek.vue'
import CallMerge from 'vue-material-design-icons/CallMerge.vue'
import ChartBar from 'vue-material-design-icons/ChartBar.vue'
import ChartBoxOutline from 'vue-material-design-icons/ChartBoxOutline.vue'
import CheckCircleOutline from 'vue-material-design-icons/CheckCircleOutline.vue'
import CheckDecagram from 'vue-material-design-icons/CheckDecagram.vue'
import ClockOutline from 'vue-material-design-icons/ClockOutline.vue'
import CloudUploadOutline from 'vue-material-design-icons/CloudUploadOutline.vue'
import Cog from 'vue-material-design-icons/Cog.vue'
import CogOutline from 'vue-material-design-icons/CogOutline.vue'
import ContentCopy from 'vue-material-design-icons/ContentCopy.vue'
import DatabaseArrowRight from 'vue-material-design-icons/DatabaseArrowRight.vue'
import DatabaseEyeOutline from 'vue-material-design-icons/DatabaseEyeOutline.vue'
import Download from 'vue-material-design-icons/Download.vue'
import EyeOutline from 'vue-material-design-icons/EyeOutline.vue'
import FileChartOutline from 'vue-material-design-icons/FileChartOutline.vue'
import FileClockOutline from 'vue-material-design-icons/FileClockOutline.vue'
import FileCompare from 'vue-material-design-icons/FileCompare.vue'
import FileDocument from 'vue-material-design-icons/FileDocument.vue'
import FileDocumentCheckOutline from 'vue-material-design-icons/FileDocumentCheckOutline.vue'
import FileDocumentEditOutline from 'vue-material-design-icons/FileDocumentEditOutline.vue'
import Folder from 'vue-material-design-icons/Folder.vue'
import FolderMultiple from 'vue-material-design-icons/FolderMultiple.vue'
import FolderOutline from 'vue-material-design-icons/FolderOutline.vue'
import FormatListBulleted from 'vue-material-design-icons/FormatListBulleted.vue'
import FormatListNumbered from 'vue-material-design-icons/FormatListNumbered.vue'
import History from 'vue-material-design-icons/History.vue'
import KeyChain from 'vue-material-design-icons/KeyChain.vue'
import LightbulbOnOutline from 'vue-material-design-icons/LightbulbOnOutline.vue'
import LinkVariant from 'vue-material-design-icons/LinkVariant.vue'
import ListBoxOutline from 'vue-material-design-icons/ListBoxOutline.vue'
import Lock from 'vue-material-design-icons/Lock.vue'
import LockOpen from 'vue-material-design-icons/LockOpen.vue'
import Magnify from 'vue-material-design-icons/Magnify.vue'
import MapMarkerPath from 'vue-material-design-icons/MapMarkerPath.vue'
import OfficeBuilding from 'vue-material-design-icons/OfficeBuilding.vue'
import OpenInApp from 'vue-material-design-icons/OpenInApp.vue'
import Package from 'vue-material-design-icons/Package.vue'
import PackageVariantClosed from 'vue-material-design-icons/PackageVariantClosed.vue'
import Pencil from 'vue-material-design-icons/Pencil.vue'
import PlayCircleOutline from 'vue-material-design-icons/PlayCircleOutline.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import PowerPlugOutline from 'vue-material-design-icons/PowerPlugOutline.vue'
import Publish from 'vue-material-design-icons/Publish.vue'
import PublishOff from 'vue-material-design-icons/PublishOff.vue'
import ShieldAccountOutline from 'vue-material-design-icons/ShieldAccountOutline.vue'
import Sitemap from 'vue-material-design-icons/Sitemap.vue'
import StorefrontOutline from 'vue-material-design-icons/StorefrontOutline.vue'
import StoreOutline from 'vue-material-design-icons/StoreOutline.vue'
import Sync from 'vue-material-design-icons/Sync.vue'
import Table from 'vue-material-design-icons/Table.vue'
import TableColumn from 'vue-material-design-icons/TableColumn.vue'
import TagArrowRight from 'vue-material-design-icons/TagArrowRight.vue'
import TagOutline from 'vue-material-design-icons/TagOutline.vue'
import TextBox from 'vue-material-design-icons/TextBox.vue'
import Translate from 'vue-material-design-icons/Translate.vue'
import TrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import Tune from 'vue-material-design-icons/Tune.vue'
import ViewDashboardOutline from 'vue-material-design-icons/ViewDashboardOutline.vue'
import Web from 'vue-material-design-icons/Web.vue'

export default {
	AccountGroup,
	AlertCircleOutline,
	AlertOutline,
	ArchiveOutline,
	ArrowLeft,
	BookOpenPageVariantOutline,
	BookOpenVariant,
	BookOpenVariantOutline,
	Bookshelf,
	Bullhorn,
	CalendarClock,
	CalendarWeek,
	CallMerge,
	ChartBar,
	ChartBoxOutline,
	CheckCircleOutline,
	CheckDecagram,
	ClockOutline,
	CloudUploadOutline,
	Cog,
	CogOutline,
	ContentCopy,
	DatabaseArrowRight,
	DatabaseEyeOutline,
	Download,
	EyeOutline,
	FileChartOutline,
	FileClockOutline,
	FileCompare,
	FileDocument,
	FileDocumentCheckOutline,
	FileDocumentEditOutline,
	Folder,
	FolderMultiple,
	FolderOutline,
	FormatListBulleted,
	FormatListNumbered,
	History,
	KeyChain,
	LightbulbOnOutline,
	LinkVariant,
	ListBoxOutline,
	Lock,
	LockOpen,
	Magnify,
	MapMarkerPath,
	OfficeBuilding,
	OpenInApp,
	Package,
	PackageVariantClosed,
	Pencil,
	PlayCircleOutline,
	Plus,
	PowerPlugOutline,
	Publish,
	PublishOff,
	ShieldAccountOutline,
	Sitemap,
	StorefrontOutline,
	StoreOutline,
	Sync,
	Table,
	TableColumn,
	TagArrowRight,
	TagOutline,
	TextBox,
	Translate,
	TrashCanOutline,
	Tune,
	ViewDashboardOutline,
	Web,
}
