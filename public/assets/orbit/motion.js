const planet = document.querySelector('#planet');
const control = document.querySelector('#motion');
const preference = matchMedia('(prefers-reduced-motion: reduce)');
function playPlanet() {
    if (!planet.src) planet.src = '/assets/orbit/earth.mp4';
    planet.play().catch(() => { control.textContent = 'Включить фон'; });
}
function followPreference() {
    if (preference.matches) planet.pause();
    else playPlanet();
    control.textContent = planet.paused ? 'Включить фон' : 'Приостановить фон';
}
planet.addEventListener('play', () => { control.textContent = 'Приостановить фон'; });
planet.addEventListener('pause', () => { control.textContent = 'Включить фон'; });
planet.addEventListener('error', () => { control.hidden = true; });
control.addEventListener('click', () => planet.paused ? playPlanet() : planet.pause());
control.hidden = false;
preference.addEventListener('change', followPreference);
followPreference();
