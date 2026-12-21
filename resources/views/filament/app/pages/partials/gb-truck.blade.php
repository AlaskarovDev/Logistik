{{-- Loading operation: a vehicle's real image with its pallet places filled by the assigned orders.
     $vid: the Alpine expression of the vehicle id (e.g. "vid" in a loop, "modalVehicle" in the modal). --}}
<div class="qsl-side is-photo" :style="`--ratio:${vehicle({{ $vid }}).ratio}`">
    <img :src="vehicle({{ $vid }}).image" alt="" draggable="false">
    <div class="qsl-side-box" :style="boxStyle({{ $vid }})">
        <template x-for="(col, ci) in layout({{ $vid }}).cols" :key="ci">
            <div class="qsl-side-col">
                <div class="qsl-skid" :class="col.used ? '' : 'is-empty'"></div>
                <template x-for="(slot, ri) in col.stack" :key="ri">
                    <div class="qsl-crate" :class="slot ? ('is-loaded' + (slot.ret ? ' qgb-crate-ret' : '')) : 'is-free'"
                         :style="slot ? `--c:${slot.color}` : ''" :title="slot ? slot.title : ''"></div>
                </template>
            </div>
        </template>
    </div>
</div>
