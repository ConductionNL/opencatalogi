/**
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
import { useDropZone, useFileDialog } from '@vueuse/core'
import { ref } from 'vue'
import { objectStore } from './../store/store.js'

/**
 * The allowed data types as a list, or null when any type is allowed.
 *
 * @param {string|Array<string>|undefined} allowedFileTypes One type or several.
 * @return {Array<string>|null} The types.
 */
function dataTypesOf(allowedFileTypes) {
	if (!allowedFileTypes) {
		return null
	}
	return Array.isArray(allowedFileTypes) ? allowedFileTypes : [allowedFileTypes]
}

/**
 * The file dialog's accept string for the allowed data types.
 *
 * @param {Array<string>|null} dataTypes The allowed types, or null for any.
 * @return {string} The accept string.
 */
function acceptOf(dataTypes) {
	return Array.isArray(dataTypes) ? dataTypes.join(',') : '*'
}

/**
 * The names of the files a store list holds: each file's name, or its title
 * when it has no name. A list that cannot be read holds none.
 *
 * @param {() => object|undefined} readList Reads the list.
 * @return {Array<string>} The names.
 */
function namesIn(readList) {
	try {
		const list = readList()
		const results = Array.isArray(list?.results) ? list.results : []
		return results.map((f) => f?.name || f?.title).filter(Boolean)
	} catch (_) {
		return []
	}
}

/**
 * The files the active publication's related data holds.
 *
 * @return {object|undefined} The files list.
 */
function relatedFiles() {
	return (
		objectStore.getRelatedData
		&& objectStore.getRelatedData('publication', 'files')
	)
}

/**
 * The publication attachments collection.
 *
 * @return {object|undefined} The collection.
 */
function attachmentCollection() {
	return (
		objectStore.getCollection
		&& objectStore.getCollection('publicationAttachments')
	)
}

/**
 * Wrap a raw File into a new File with tags/status metadata.
 *
 * @param {File} file The raw file.
 * @param {Array} tags The tags to give it.
 * @return {File} The wrapped file.
 */
function wrapFile(file, tags) {
	const newFile = new File([file], file.name, {
		type: file.type,
		lastModified: file.lastModified,
	})
	defineQueueField(newFile, { name: 'tags', value: tags })
	defineQueueField(newFile, { name: 'status', value: 'pending' })

	return newFile
}

/**
 * Gives a file an own, writable, enumerable field.
 *
 * @param {File} file The file.
 * @param {{name: string, value: *}} field The field name and its first value.
 */
function defineQueueField(file, { name, value }) {
	Object.defineProperty(file, name, {
		value,
		writable: true,
		enumerable: true,
	})
}

/**
 * The files of one drop as an array; without allowMultiple only the first.
 *
 * @param {FileList|Array<File>} files The dropped files.
 * @param {boolean} allowMultiple Whether several files may be added.
 * @return {Array<File>} The files.
 */
function dropList(files, allowMultiple) {
	const list = files instanceof FileList ? Array.from(files) : files
	return list.length > 1 && !allowMultiple ? [list[0]] : list
}

/**
 * Split dropped files into the ones to add and the names already queued,
 * attached, or earlier in the same drop.
 *
 * @param {Array<File>} files The dropped files.
 * @param {Set<string>} existingNames The names that block a file; extended as files are accepted.
 * @return {{accepted: Array<File>, rejected: Array<string>}} The split.
 */
function splitDuplicates(files, existingNames) {
	const rejected = []
	const accepted = []
	for (const file of files) {
		if (existingNames.has(file.name)) {
			rejected.push(file.name)
		} else {
			accepted.push(file)
			existingNames.add(file.name)
		}
	}
	return { accepted, rejected }
}

/**
 * The file dialog for the accepted types.
 *
 * @param {string} accept The accept string.
 * @param {boolean} allowMultiple Whether several files may be picked.
 * @return {object} The file dialog composable.
 */
function fileDialog(accept, allowMultiple) {
	return useFileDialog({
		accept,
		multiple: allowMultiple,
		// Required so picking the same filename twice in a row still fires
		// change — without this the browser's <input type="file"> dedupes
		// against its own .files list and our onDrop never runs.
		reset: true,
	})
}

/**
 * The list after a drop: appended to when several files are allowed and
 * the list holds files, replaced otherwise; a drop that added nothing keeps it.
 *
 * @param {Array<File>|null} current The current list.
 * @param {{wrapped: Array<File>, allowMultiple: boolean}} drop The newly wrapped files and whether several files may be queued.
 * @return {Array<File>|null} The new list.
 */
function listAfterDrop(current, { wrapped, allowMultiple }) {
	if (allowMultiple && Array.isArray(current) && current.length > 0) {
		return [...current, ...wrapped]
	}
	return wrapped.length > 0 ? wrapped : current
}

/**
 * The list without the named file, or null when nothing is left.
 *
 * @param {Array<File>} current The current list.
 * @param {string} name The file name to drop.
 * @return {Array<File>|null} The new list.
 */
function listWithout(current, name) {
	const left = current.filter((file) => file.name !== name)
	return left.length > 0 ? left : null
}

/**
 * The names that block a new drop: everything queued plus everything
 * already attached to the publication.
 *
 * @param {Array<File>|null} queuedFiles The queued files.
 * @return {Set<string>} The names.
 */
function blockingNames(queuedFiles) {
	const queued = Array.isArray(queuedFiles) ? queuedFiles.map((f) => f.name) : []
	return new Set([
		...queued,
		...namesIn(relatedFiles),
		...namesIn(attachmentCollection),
	])
}

/**
 * Run a step once the attached files have been read, when that takes a promise.
 *
 * @param {Function|undefined} namesReady Returns a promise (or nothing).
 * @param {Function} step The step to run.
 * @return {Promise|undefined} A promise when the step had to wait.
 */
function afterNamesReady(namesReady, step) {
	const pending = namesReady && namesReady()
	if (pending) {
		return Promise.resolve(pending)
			.catch(() => {})
			.then(step)
	}
	step()
	return undefined
}

/**
 * Feed the file dialog's picks to a handler, then clear the dialog's input so
 * the same filename can be re-selected later (the duplicate-warning case).
 *
 * @param {object} dialog The file dialog composable.
 * @param {Function} onDrop The drop handler.
 */
function feedDialog(dialog, onDrop) {
	dialog.onChange((fileList) => {
		onDrop(fileList)
		try {
			dialog.reset && dialog.reset()
		} catch (_) {
			/* ignore */
		}
	})
}

/**
 * The next duplicate-rejection snapshot; seq grows on every drop so equal
 * name lists still trigger watchers.
 *
 * @param {{names: Array<string>, seq: number}} previous The last snapshot.
 * @param {Array<string>} names The names rejected by this drop.
 * @return {{names: Array<string>, seq: number}} The new snapshot.
 */
function nextRejection(previous, names) {
	return { names, seq: previous.seq + 1 }
}

/**
 * The state of one file selection: the queued files, the tags new files get
 * and the latest duplicate-rejection snapshot.
 *
 * rejectedDuplicates has the shape { names: string[], seq: number }; seq
 * increments on every drop so identical-content arrays still trigger
 * watchers (a plain string-array ref reassigned with the same contents would not).
 *
 * @return {{tags: Array, filesList: object, rejectedDuplicates: object}} The state.
 */
function newQueue() {
	return {
		tags: [],
		filesList: ref(null),
		rejectedDuplicates: ref({ names: [], seq: 0 }),
	}
}

/**
 * Cross-session and within-session duplicate filter, then queue the rest.
 *
 * @param {object} queue The selection state.
 * @param {{dropped: Array<File>, allowMultiple: boolean}} drop The dropped files and whether several files may be queued.
 */
function acceptDrop(queue, { dropped, allowMultiple }) {
	const { accepted, rejected } = splitDuplicates(dropped, blockingNames(queue.filesList.value))
	queue.rejectedDuplicates.value = nextRejection(queue.rejectedDuplicates.value, rejected)
	const wrapped = accepted.map((file) => wrapFile(file, queue.tags))
	queue.filesList.value = listAfterDrop(queue.filesList.value, { wrapped, allowMultiple })
}

/**
 * The drop handler. The duplicate filter applies to every drop path
 * (initial, additive, single-file) so the rule is uniform.
 *
 * @param {object} options The composable options.
 * @param {object} queue The selection state.
 * @return {Function} Handles dropped or picked files.
 */
function dropHandler(options, queue) {
	const { allowMultiple, onFileDrop, onFileSelect, namesReady } = options
	return (files) => {
		if (!files || files.length === 0) {
			return undefined
		}
		// Copied now: the file dialog clears its input as soon as this returns.
		const dropped = dropList(files, allowMultiple)
		return afterNamesReady(namesReady, () => {
			acceptDrop(queue, { dropped, allowMultiple })
			onFileDrop && onFileDrop()
			onFileSelect && onFileSelect()
		})
	}
}

/**
 * The functions that change the queue.
 *
 * @param {object} queue The selection state.
 * @return {{reset: Function, setFiles: Function, setTags: Function}} The controls.
 */
function queueControls(queue) {
	return {
		reset: (name = null) => {
			queue.filesList.value = name
				? listWithout(queue.filesList.value, name)
				: null
		},
		setFiles: (files) => {
			queue.filesList.value = files
			objectStore.setActiveObject('attachment', null)
		},
		setTags: (tags) => {
			queue.tags = tags
		},
	}
}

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
	const queue = newQueue()
	const onDrop = dropHandler(options, queue)
	const { isOverDropZone } = useDropZone(options.dropzone, {
		dataTypes: null,
		onDrop,
	})
	const dialog = fileDialog(
		acceptOf(dataTypesOf(options.allowedFileTypes)),
		options.allowMultiple,
	)

	feedDialog(dialog, onDrop)

	return {
		isOverDropZone,
		openFileUpload: dialog.open,
		files: queue.filesList,
		rejectedDuplicates: queue.rejectedDuplicates,
		...queueControls(queue),
	}
}
