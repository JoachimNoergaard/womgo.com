(function () {
    var key = 'womgo_stay_logged_in';
    var checkbox = document.querySelector('input[name="stay_logged_in"]');
    if (!checkbox) {
        return;
    }
    try {
        if (localStorage.getItem(key) === '1') {
            checkbox.checked = true;
        }
    } catch (e) {
        // localStorage unavailable
    }
    checkbox.addEventListener('change', function () {
        try {
            if (checkbox.checked) {
                localStorage.setItem(key, '1');
            } else {
                localStorage.removeItem(key);
            }
        } catch (e) {
            // ignore
        }
    });
})();
