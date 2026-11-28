{{-- Every kiosk terminal screen is the React app. The layout mounts the React
     shell and hands it the payload built by KioskController::kioskReactViewData();
     which screen renders is decided client-side from `kioskReactScreen`. --}}
@extends('layouts.kiosk')
