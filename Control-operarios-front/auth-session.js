const DURACION_SESION_MS = 2 * 60 * 60 * 1000;
const URL_SESION = 'https://asistencia.rhelectronics.com.co/backend-control-operarios/controllers/sesion.php';

function cerrarSesionLocal() {
    localStorage.removeItem('usuarioSesion');
    localStorage.removeItem('sesionIniciadaEn');
    window.location.replace('login.html');
}

function obtenerSesionActiva(rolRequerido) {
    let usuario = null;
    try {
        usuario = JSON.parse(localStorage.getItem('usuarioSesion') || 'null');
    } catch (error) {
        cerrarSesionLocal();
        return null;
    }

    const inicioSesion = Number(localStorage.getItem('sesionIniciadaEn'));
    const tiempoTranscurrido = Date.now() - inicioSesion;
    if (!usuario || !Number.isFinite(inicioSesion) || tiempoTranscurrido < 0 || tiempoTranscurrido >= DURACION_SESION_MS) {
        cerrarSesionLocal();
        return null;
    }

    if (rolRequerido) {
        const rolesPermitidos = Array.isArray(rolRequerido) ? rolRequerido : [rolRequerido];
        if (!rolesPermitidos.includes(usuario.rol)) {
            window.location.replace('login.html');
            return null;
        }
    }

    window.setTimeout(cerrarSesionLocal, DURACION_SESION_MS - tiempoTranscurrido);
    return usuario;
}

async function verificarSesionServidor() {
    try {
        const respuesta = await fetch(URL_SESION, {
            method: 'GET',
            credentials: 'include',
            cache: 'no-store'
        });
        const resultado = await respuesta.json();
        if (!respuesta.ok || !resultado.exito) {
            cerrarSesionLocal();
            return null;
        }
        return resultado.usuario;
    } catch (error) {
        cerrarSesionLocal();
        return null;
    }
}