import { useDropZone, useFileDialog } from '@vueuse/core'
import { computed, ref } from 'vue'
import { objectStore } from './../store/store.js'

/**
 * File selection composable
 *
 * @param {Array} options `namesReady` may return a promise of the attached
 *   files being read; a drop then waits for it before the duplicate check.
 *
 * Special thanks to Github user adamreisnz for creating most of this file
 * https://github.com/adamreisnz
 * https://github.com/vueuse/vueuse/issues/4085
 *
 * @spec openspec/specs/file-management/spec.md
 */
export function useFileSelection(options) {
	// Extract options
	const {
		dropzone,
		allowMultiple,
		allowedFileTypes,
		onFileDrop,
		onFileSelect,
		namesReady,
	} = options

	// Data types computed ref
	const dataTypes = computed(() => {
		if (allowedFileTypes) {
			if (!Array.isArray(allowedFileTypes)) {
				return [allowedFileTypes]
			}
			return allowedFileTypes
		}
		return null
	})

	let tags = []
	const setTags = (_tags) => {
		tags = _tags
	}

	// Accept string computed ref
	const accept = computed(() => {
		if (Array.isArray(dataTypes.value)) {
			return dataTypes.value.join(',')
		}
		return '*'
	})

	// Reactive snapshot of the most recent duplicate-rejection event.
	// Shape: { names: string[], seq: number } where seq increments on every
	// drop so identical-content arrays still trigger watchers (a plain
	// string-array ref reassigned with the same contents would not).
	const rejectedDuplicates = ref({ names: [], seq: 0 })

	// Build the set of filenames that should block a new drop: everything
	// currently queued plus everything already attached to the publication.
	// Reads from both possible sources because depending on how the user got
	// to the modal one or the other may be the populated one:
	//   - relatedData.publication.files is what ViewObject fetches and renders
	//   - collections.publicationAttachments is what PublicationDetail / a prior
	//     upload populates
	const getExistingNames = () => {
		const queued = Array.isArray(filesList.value)
			? filesList.value.map((f) => f.name)
			: []
		const attached = []
		try {
			const related =
				objectStore.getRelatedData
				&& objectStore.getRelatedData('publication', 'files')
			const relatedResults = Array.isArray(related?.results)
				? related.results
				: []
			for (const f of relatedResults) {
				if (f?.name) attached.push(f.name)
				else if (f?.title) attached.push(f.title)
			}
		} catch (_) {
			/* ignore */
		}
		try {
			const attCol =
				objectStore.getCollection
				&& objectStore.getCollection('publicationAttachments')
			const colResults = Array.isArray(attCol?.results) ? attCol.results : []
			for (const f of colResults) {
				if (f?.name) attached.push(f.name)
				else if (f?.title) attached.push(f.title)
			}
		} catch (_) {
			/* ignore */
		}
		return new Set([...queued, ...attached])
	}

	// Wrap a raw File into a new File with tags/status metadata.
	const wrapFile = (file) => {
		const newFile = new File([file], file.name, {
			type: file.type,
			lastModified: file.lastModified,
		})
		Object.defineProperty(newFile, 'tags', {
			value: tags,
			writable: true,
			enumerable: true,
		})
		Object.defineProperty(newFile, 'status', {
			value: 'pending',
			writable: true,
			enumerable: true,
		})
		return newFile
	}

	// Cross-session + within-session duplicate filter, then queue the rest.
	// Applies to every drop path (initial, additive, single-file) so the rule
	// is uniform.
	const acceptDrop = (files) => {
		const existingNames = getExistingNames()
		const rejected = []
		const accepted = []
		for (const file of files) {
			if (existingNames.has(file.name)) {
				rejected.push(file.name)
			} else {
				accepted.push(file)
				// Block subsequent files in the same drop from re-adding the
				// same name (defensive — duplicates within a single drop).
				existingNames.add(file.name)
			}
		}
		rejectedDuplicates.value = {
			names: rejected,
			seq: rejectedDuplicates.value.seq + 1,
		}

		const wrapped = accepted.map(wrapFile)

		if (
			allowMultiple
			&& Array.isArray(filesList.value)
			&& filesList.value.length > 0
		) {
			filesList.value = [...filesList.value, ...wrapped]
		} else {
			filesList.value = wrapped.length > 0 ? wrapped : filesList.value
		}

		onFileDrop && onFileDrop()
		onFileSelect && onFileSelect()
	}

	// Handling of files drop. When `namesReady` returns a pending read of the
	// attached files, the duplicate check waits for it.
	const onDrop = (files) => {
		if (!files || files.length === 0) {
			return undefined
		}
		// Copied now: the file dialog clears its input as soon as this returns.
		let dropped = Array.from(files)
		if (dropped.length > 1 && !allowMultiple) {
			dropped = [dropped[0]]
		}

		const pending = namesReady && namesReady()
		if (pending) {
			return Promise.resolve(pending)
				.catch(() => {})
				.then(() => acceptDrop(dropped))
		}
		acceptDrop(dropped)
		return undefined
	}

	const reset = (name = null) => {
		if (name) {
			filesList.value =
				filesList.value.filter((file) => file.name !== name).length > 0
					? filesList.value.filter((file) => file.name !== name)
					: null
		} else {
			filesList.value = null
		}
	}
	const setFiles = (files) => {
		filesList.value = files
		objectStore.setActiveObject('attachment', null)
	}

	// Setup dropzone and file dialog composables
	const { isOverDropZone } = useDropZone(dropzone, { dataTypes: null, onDrop })
	const {
		onChange,
		open,
		reset: resetFileDialog,
	} = useFileDialog({
		accept: accept.value,
		multiple: allowMultiple,
		// Required so picking the same filename twice in a row still fires
		// change — without this the browser's <input type="file"> dedupes
		// against its own .files list and our onDrop never runs.
		reset: true,
	})

	const filesList = ref(null)

	// Use onChange handler. After consuming the FileList, also clear the
	// underlying input so the same filename can be re-selected later (covers
	// the duplicate-warning re-trigger case).
	onChange((fileList) => {
		onDrop(fileList)
		try {
			resetFileDialog && resetFileDialog()
		} catch (_) {
			/* ignore */
		}
	})

	// Expose interface
	return {
		isOverDropZone,
		openFileUpload: open,
		files: filesList,
		reset,
		setFiles,
		setTags,
		rejectedDuplicates,
	}
}
