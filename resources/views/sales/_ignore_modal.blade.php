{{-- Ignore one sale (the order page) or the ticked ones (the list): #ignoreModal, #ignoreNote, #confirmIgnore; #ignoreCount says how many. --}}
<div class="modal fade" id="ignoreModal" tabindex="-1" aria-labelledby="ignoreTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" id="ignoreTitle"><i class="bx bx-hide text-secondary me-2"></i>Ignore <span id="ignoreCount">this sale</span>?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-dark mb-2">It leaves the lists, the counts, the sidebar's number and the sales flows (no reminder goes to the buyer), and waits in the <b>Ignored</b> tab, where you can bring it back.</p>
                <p class="text-secondary small mb-2">Nothing changes in its business. It comes back by itself if it is paid, or if a new receipt comes in and needs a person. Paid and refunded sales cannot be ignored.</p>
                <label class="form-label text-dark" for="ignoreNote">Why (optional, only you see it)</label>
                <input type="text" class="form-control" id="ignoreNote" maxlength="300" placeholder="e.g. Test checkout, or the buyer paid another way">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-dark" id="confirmIgnore"><i class="bx bx-hide me-1"></i>Ignore</button>
            </div>
        </div>
    </div>
</div>
