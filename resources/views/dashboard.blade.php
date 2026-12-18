<x-app-layout>

@if(session('success'))
<script>
alert("{{ session('success') }}");
</script>
@endif

@if(session('error'))
<script>
alert(@json(session('error')));
</script>
@endif

<x-slot name="header">
<div class="mobile-header flex items-center justify-between w-full">
<div class="flex items-center gap-3">
<span class="font-semibold text-lg">LSAF HR</span>
</div>
</div>
</x-slot>

<div class="space-y-4">

<!-- GREETING -->
<div class="bg-white p-4 rounded-xl shadow">
<h2 class="text-lg font-semibold">
As-salamu alaykum (السلام عليكم) {{ Auth::user()->name }}
</h2>
<p class="text-sm text-gray-500">
Welcome to your HR dashboard
</p>
</div>

<!-- ✅ LIVE CLOCK -->
<div class="bg-white p-4 rounded-xl shadow text-center">
<h5 id="currentDate" class="font-semibold text-gray-700"></h5>
<h2 id="currentTime" class="text-blue-600 text-2xl font-bold"></h2>
</div>

@php
$nextHoliday = \App\Models\Holiday::where(function($q){
$q->where('for_all',1)->orWhere('user_id',auth()->id());
})
->whereDate('start_date','>=',now())
->orderBy('start_date')
->first();
@endphp

<!-- Next Holiday -->
<div class="bg-white shadow rounded-xl p-5 text-center">
<h3 class="text-gray-600 mb-2">Next Holiday</h3>

@if($nextHoliday)
<div class="text-lg font-bold text-green-700">
{{ $nextHoliday->title }}
</div>

<div class="text-sm text-gray-500">
{{ \Carbon\Carbon::parse($nextHoliday->start_date)->format('d M Y') }}
({{ \Carbon\Carbon::parse($nextHoliday->start_date)->format('l') }})
</div>
@else
<div class="text-gray-400">No upcoming holidays</div>
@endif

</div>

<!-- ATTENDANCE -->
<div class="bg-white p-5 rounded-xl shadow text-center">
<h3 class="text-gray-600 mb-2">Attendance</h3>

@php
// A placeholder row (marked absent at 11:45, no clock-in) is not a clock-in:
// showing Clock Out for it is what stopped late staff marking attendance.
$today = \App\Models\Attendance::todayFor(auth()->id());
@endphp

@if(!$today || !$today->hasClockedIn())

<button type="button"
onclick="attendanceAction('{{ route('attendance.clockin') }}', this)"
class="bg-green-500 text-white px-6 py-2 rounded-lg shadow hover:bg-green-600 disabled:opacity-60">
Clock In
</button>

<div id="locationStatus" class="mt-2 font-semibold text-sm"></div>

@elseif($today && !$today->clock_out)

<button type="button"
onclick="attendanceAction('{{ route('attendance.clockout') }}', this)"
class="bg-red-500 text-white px-6 py-2 rounded-lg shadow hover:bg-red-600 disabled:opacity-60">
Clock Out
</button>

@else

<button class="bg-gray-400 text-white px-6 py-2 rounded-lg shadow" disabled>
Today's Attendance Completed
</button>

@endif

@if(!$today || !$today->hasClockedIn())
<div class="mt-2 text-gray-500 text-sm">Status: Not Clocked In</div>
@elseif($today && !$today->clock_out)
<div class="mt-2 text-green-600 text-sm font-semibold">Status: Present</div>
@else
<div class="mt-2 text-blue-600 text-sm font-semibold">Status: Completed</div>
@endif

</div>

<!-- WORKING TIME -->
<div class="bg-white p-5 rounded-xl shadow text-center">
<h3 class="text-gray-600 mb-2">Working Time Today</h3>
<div id="workingTimer" class="text-2xl font-bold text-blue-600">00:00:00</div>
</div>

<!-- QUICK ACTIONS -->
<div class="grid grid-cols-2 gap-3">

<a href="{{ route('attendance.index') }}" class="bg-white shadow rounded-xl p-4 text-center">
<div class="text-2xl">⏰</div>
<div class="text-sm mt-1">My Attendance</div>
</a>

<a href="{{ route('leave.index') }}" class="bg-white shadow rounded-xl p-4 text-center">
<div class="text-2xl">📅</div>
<div class="text-sm mt-1">My Leave</div>
</a>

<a href="{{ route('salary.index') }}" class="bg-white shadow rounded-xl p-4 text-center">
<div class="text-2xl">💰</div>
<div class="text-sm mt-1">Salary Slips</div>
</a>

<a href="{{ route('loan.my') }}" class="bg-white shadow rounded-xl p-4 text-center">
<div class="text-2xl">🏦</div>
<div class="text-sm mt-1">My Loans</div>
</a>

<a href="{{ route('cafe.launch') }}" class="bg-white shadow rounded-xl p-4 text-center">
<div class="text-2xl">☕</div>
<div class="text-sm mt-1">Cafe</div>
</a>

</div>

</div>

<!-- CLOCK SCRIPT -->
<script>
function updateClock() {
    const now = new Date();
    const date = now.toLocaleDateString('en-GB', { weekday:'long', year:'numeric', month:'long', day:'numeric' });
    const time = now.toLocaleTimeString('en-GB', { hour12:false });

    document.getElementById('currentDate').innerText = date;
    document.getElementById('currentTime').innerText = time;
}
setInterval(updateClock,1000);
updateClock();
</script>

<!-- TIMER -->
<script>
let clockInTime = "{{ $today && $today->clock_in ? $today->clock_in : '' }}";
let clockOutTime = "{{ $today && $today->clock_out ? $today->clock_out : '' }}";

function updateTimer(){
if(!clockInTime || clockOutTime) return;

let start = new Date(clockInTime);
let now = new Date();
let diff = Math.floor((now - start)/1000);

let hrs = Math.floor(diff/3600);
let mins = Math.floor((diff%3600)/60);
let secs = diff%60;

document.getElementById("workingTimer").innerHTML =
String(hrs).padStart(2,'0') + ":" +
String(mins).padStart(2,'0') + ":" +
String(secs).padStart(2,'0');
}
setInterval(updateTimer,1000);
</script>

@include('partials.attendance-modal')

</x-app-layout>
