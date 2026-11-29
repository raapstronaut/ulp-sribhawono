/// Batas tunggu satu permintaan API.
///
/// Dibuat longgar karena sinyal di lapangan sering lemah dan server dev
/// (Neon) bisa butuh 8–12 detik per permintaan lewat hotspot seluler.
const apiTimeout = Duration(seconds: 30);
