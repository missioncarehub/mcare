<dialog id="studio-confirm-modal" closedby="any" aria-labelledby="studio-confirm-title" class="studio-confirm-dialog">
    <div class="p-5 sm:p-6 space-y-4">
        <div class="space-y-1.5">
            <h2 id="studio-confirm-title" class="text-base font-bold text-gray-900 dark:text-white">Confirm Action</h2>
            <p id="studio-confirm-message" class="text-xs leading-relaxed text-gray-600 dark:text-gray-300"></p>
        </div>
        <form method="dialog" class="flex items-center justify-end gap-2 pt-2">
            <button type="submit"
                    value="cancel"
                    autofocus
                    class="min-h-[44px] px-4 py-2 text-xs font-semibold rounded-lg text-gray-700 bg-gray-100 hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700 transition-colors">
                Cancel
            </button>
            <button type="submit"
                    id="studio-confirm-accept"
                    value="confirm"
                    class="min-h-[44px] px-4 py-2 text-xs font-semibold rounded-lg text-white bg-red-600 hover:bg-red-700 transition-colors">
                Continue
            </button>
        </form>
    </div>
</dialog>
