; Older versions kept uploaded pictures and design files inside the
; program folder, which is emptied when a new version is installed. Move them
; to safety first. The app does the same at every start.
!macro customInit
  ${if} ${FileExists} "$INSTDIR\resources\public\uploads\*.*"
    CreateDirectory "$APPDATA\BeamLink POS\public\uploads"
    CopyFiles /SILENT "$INSTDIR\resources\public\uploads\*.*" "$APPDATA\BeamLink POS\public\uploads"
  ${endif}
!macroend
