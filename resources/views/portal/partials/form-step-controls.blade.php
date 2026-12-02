{{-- Back and Next buttons of one step of the portal form; the step script shows them. Save draft stays below every step. --}}
<div class="d-flex flex-wrap gap-2 mb-4" data-step-controls hidden>
    @if($step > 1)
        <button class="btn btn-outline-secondary" type="button" data-step-go="back"><i class="bi bi-arrow-left me-2" aria-hidden="true"></i>Back</button>
    @endif
    @if($step < 4)
        <button class="btn btn-primary" type="button" data-step-go="next">Next<i class="bi bi-arrow-right ms-2" aria-hidden="true"></i></button>
    @endif
</div>
